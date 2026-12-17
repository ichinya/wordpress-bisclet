<?php
defined('ABSPATH') || exit;

/** Server-rendered cookie choices for a reader form. A choice never proves age or access. */
final class Bisclet_Entry {
    public static function cookie_name(): string {
        return 'bisclet_choice_' . substr(hash('sha256', home_url('/')), 0, 12);
    }

    private static function signature(string $body): string {
        $revision = Bisclet::consent_revision(Bisclet::conditions());
        return hash_hmac('sha256', self::cookie_name() . '|' . $revision . '|' . $body, wp_salt('nonce'));
    }

    public static function token(array $data, int $expiry, bool $bootstrap = false): string {
        $state = array('consent_id' => $data['consent_id'], 'event_id' => $data['event_id'], 'revision' => $data['revision'],
            'categories' => $data['categories'], 'bootstrap' => $bootstrap);
        $body = $expiry . '.' . rtrim(strtr(base64_encode(wp_json_encode($state)), '+/', '-_'), '=');
        return $body . '.' . self::signature($body);
    }

    private static function signed_choice(): array {
        $value = $_COOKIE[self::cookie_name()] ?? '';
        if (!is_string($value) || strlen($value) > 1024) { return array(); }
        // The browser can immediately narrow a signed choice while a withdrawal is offline.
        $limit = array();
        if (preg_match('/\.r([01])([01])$/D', $value, $limit)) { $value = substr($value, 0, -4); }
        if (!preg_match('/^([0-9]{10})\\.([a-zA-Z0-9_-]+)\\.([0-9a-f]{64})$/D', $value, $parts)
            || (int) $parts[1] <= time() || !hash_equals(self::signature($parts[1] . '.' . $parts[2]), $parts[3])) { return array(); }
        $choice = json_decode(base64_decode(strtr($parts[2], '-_', '+/')), true);
        if ($limit) {
            $choice['categories']['analytics'] = $choice['categories']['analytics'] && '1' === $limit[1];
            $choice['categories']['marketing'] = $choice['categories']['marketing'] && '1' === $limit[2];
            $choice['bootstrap'] = false;
        }
        $choice['expires_at'] = (int) $parts[1];
        return $choice;
    }

    public static function has_choice(): bool {
        return (bool) self::signed_choice();
    }

    /** Hand a native form decision to the browser settings once. */
    public static function browser_seed(): ?array {
        $choice = self::signed_choice();
        if (empty($choice['bootstrap'])) { return null; }
        unset($choice['bootstrap']);
        $choice += array('schema' => 1, 'recorded' => true, 'consent_revision' => Bisclet::consent_revision(Bisclet::conditions()));
        return array('cookie' => $_COOKIE[self::cookie_name()], 'ack' => self::token($choice, $choice['expires_at']), 'choice' => $choice);
    }

    public static function fields(): void {
        $s = Bisclet::settings();
        $services = Bisclet::services();
        $current = self::signed_choice()['categories'] ?? null;
        $ready = Bisclet::documents_ready();
        ?>
        <fieldset><legend><?php echo esc_html($s['title']); ?></legend>
        <p><?php echo esc_html($s['text']); ?></p>
        <label><input type="checkbox" checked disabled> <?php esc_html_e('Essential', 'bisclet'); ?></label>
        <?php foreach (Bisclet::category_meta() as $key => $meta) :
            $members = array_filter($services, static fn($service) => $key === $service['category']);
            if (!$members) { continue; }
            $allowed = Bisclet::category_ready($key); ?>
            <p><label><input type="checkbox" name="bisclet_categories[]" value="<?php echo esc_attr($key); ?>" <?php checked($allowed && ($current === null || !empty($current[$key]))); ?> <?php disabled(!$allowed); ?>> <?php echo esc_html($meta['label']); ?></label></p>
            <p><?php echo esc_html($meta['description']); ?></p>
        <?php endforeach; ?>
        <?php if (!$ready && array_filter($services, static fn($service) => $service['category'] === 'marketing')) { echo '<p>' . esc_html__('Marketing cookies are currently off.', 'bisclet') . '</p>'; } ?>
        <?php foreach (array('policy_text' => __('Privacy policy', 'bisclet'), 'consent_text' => __('Consent statement', 'bisclet')) as $field => $label) {
            if ($s[$field] !== '') { echo '<details><summary>' . esc_html($label) . '</summary>' . wpautop(esc_html($s[$field])) . '</details>'; }
        } ?>
        </fieldset>
        <?php
    }

    /** The caller first validates its own scoped form and its reader confirmations. */
    public static function save(array $selected, string $revision, string $event_id, string $consent_id) {
        if (array_diff($selected, array('analytics', 'marketing'))) { return new WP_Error('bisclet_invalid', __('Invalid decision.', 'bisclet')); }
        $conditions = Bisclet::conditions();
        $categories = array('necessary' => true, 'analytics' => in_array('analytics', $selected, true), 'marketing' => in_array('marketing', $selected, true));
        $current = self::signed_choice();
        $action = $selected ? ($current ? 'change' : 'accept') : ($current ? 'revoke' : 'deny');
        $data = array('action' => $action, 'event_id' => $event_id,
            'consent_id' => $current['consent_id'] ?? $consent_id, 'categories' => $categories, 'revision' => $revision, 'locale' => $conditions['locale']);
        $request = new WP_REST_Request('POST', '/bisclet/v1/decision');
        $origin = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
        $request->set_header('Origin', is_string($origin) ? wp_unslash($origin) : '');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($data));
        $allowed = Bisclet_Journal::permission($request);
        if (is_wp_error($allowed)) { return $allowed; }
        $response = Bisclet_Journal::record($request);
        if (is_wp_error($response)) { return $response; }
        $expiry = $response->get_data()['expires_at'];
        $cookie = self::token($data, $expiry, true);
        if (!setcookie(self::cookie_name(), $cookie, array('expires' => $expiry, 'path' => '/', 'samesite' => 'Lax', 'secure' => is_ssl()))) {
            return new WP_Error('bisclet_storage', __('Your choice could not be recorded.', 'bisclet'));
        }
        // A no-JS change must also block any previous localStorage grant until the browser imports this choice.
        $block = rawurlencode(Bisclet::config()['storageKey']) . '-withdrawn';
        setcookie($block, '1', array('expires' => $expiry, 'path' => '/', 'samesite' => 'Lax', 'secure' => is_ssl()));
        $_COOKIE[self::cookie_name()] = $cookie;
        return true;
    }
}

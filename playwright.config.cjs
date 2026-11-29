const { defineConfig } = require('@playwright/test');
module.exports = defineConfig({
    testDir: './tests', testMatch: '*.spec.cjs', workers: 1,
    use: { browserName: 'chromium', headless: true, viewport: { width: 1280, height: 850 } },
    webServer: { command: 'php -S 127.0.0.1:9087 tests/fixture.php', url: 'http://127.0.0.1:9087', reuseExistingServer: false, stdout: 'ignore', stderr: 'ignore' }
});

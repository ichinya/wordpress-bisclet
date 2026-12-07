# Подача Bisclet в WordPress.org

Для первичной заявки загрузите `dist/bisclet-0.1.3.zip` из аккаунта `ichi-nya`. Публичное название и желаемый slug — `Bisclet` и `bisclet`. Интерфейс плагина русскоязычный, описание для каталога находится в `readme.txt`. [Форма подачи](https://wordpress.org/plugins/developers/add/)

## Текст для поля Additional Information

> Bisclet provides a Russian-language cookie consent banner and stores decisions and the displayed terms in the site's own database. The optional Yandex Metrica integration requires a counter ID, configured policy and consent documents, and the visitor's analytics permission. The external service, data sent and provider policies are documented in the readme.
>
> To review the banner, activate Bisclet on a standard theme and open the front end in a fresh browser profile. The footer button “Настройки cookie” reopens the settings. You can test refusal and the local journal without a Yandex account. In Settings → Печеньки → Журнал, an administrator can view the decision and export it as CSV.

## Проверенный архив

- Повторная проверка 2 декабря 2026 года. Версия 0.1.3, SHA-256 проверенного ZIP — `0ba3a29bc6fce7e20175448671ea4b779866267b0d42b865b1cae42c36dd977e`.
- В архиве восемь файлов. Проверены CRC, содержимое по исходникам, установка, активация, три вкладки админки и экспорт по идентификатору согласия.
- Plugin Check 2.2.0 на WordPress 7.1.5 с активным Bisclet выдал 0 ошибок и 2 предупреждения: EnqueuedStylesScope и EnqueuedScriptsScope. На каждой публичной HTML-странице посетителю нужны баннер и кнопка в подвале, чтобы изменить или отозвать согласие. CSS и JS входят в архив.
- На WordPress 6.5 с PHP 8.0.30 и WordPress 7.1.5 с PHP 8.5.0 архив установился и активировался. На каждой связке прошли все 34 серверные проверки и открылись три вкладки админки.
- Код из ZIP прошёл 27 тестов в Chromium. В отдельном браузерном прогоне на WordPress 7.1.5 проверены отказ, разрешение аналитики, отзыв, журнал и содержимое выгруженного CSV. Проверены также закрытый предпросмотр администратора и отказ в экспорте при неверном фильтре. Загрузчик Метрики был подменён локально.

В коде указаны причины точечных исключений PHPCS для прямых запросов к таблицам плагина и параметров навигации. Экран журнала кеширует страницы до минуты и сбрасывает кеш при изменении записей. Подтверждение согласия и CSV читают записи непосредственно из базы.

## После одобрения

GitHub Actions публикует Bisclet через workflow `WordPress.org SVN`. Для репозитория GitHub нужен Actions secret `WPORG_SVN_PASSWORD` с отдельным SVN-паролем учётной записи `Ichi-nya`.

- Push в `main` синхронизирует содержимое установочного ZIP с SVN `trunk/`, а снимки из `wordpress-org-assets/` — с верхнеуровневым каталогом SVN `assets/`. При существующем релизе `Stable tag` продолжает указывать на него.
- Для выпуска укажите одну версию в `bisclet.php`, `package.json`, `package-lock.json` и `readme.txt`. После успешной сборки `main` поставьте на проверенный коммит Git-тег, например `v0.1.3`, и отправьте его в GitHub. CI опубликует именно содержимое этого коммита в SVN `tags/0.1.3/` и обновит `Stable tag`.
- Pull request запускает тесты и проверку сборки. Публикация выполняется только при push. Повторный запуск с теми же файлами сохраняет существующую SVN-ревизию.

[Руководство WordPress.org по SVN](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/)

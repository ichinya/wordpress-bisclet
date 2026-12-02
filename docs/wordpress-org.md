# Подача Bisclet в WordPress.org

Для первичной заявки загрузите `dist/bisclet-0.1.2.zip` из аккаунта `ichi-nya`. Публичное название и желаемый slug — `Bisclet` и `bisclet`. Интерфейс плагина русскоязычный, описание для каталога находится в `readme.txt`. [Форма подачи](https://wordpress.org/plugins/developers/add/)

## Текст для поля Additional Information

> Bisclet provides a Russian-language cookie consent banner and stores decisions and the displayed terms in the site's own database. The optional Yandex Metrica integration requires a counter ID, configured policy and consent documents, and the visitor's analytics permission. The external service, data sent and provider policies are documented in the readme.
>
> To review the banner, activate Bisclet on a standard theme and open the front end in a fresh browser profile. The footer button “Настройки cookie” reopens the settings. You can test refusal and the local journal without a Yandex account. In Settings → Печеньки → Журнал, an administrator can view the decision and export it as CSV.

## Проверенный архив

- Повторная проверка 2 декабря 2026 года. Версия 0.1.2, SHA-256 проверенного ZIP — `f5eeeccdc83723d960ead480997abf4a3ef17fd51fb4d112da29241ce54643e5`.
- В архиве восемь файлов. Проверены CRC, содержимое по исходникам, установка, активация, три вкладки админки и экспорт по идентификатору согласия.
- Plugin Check 2.2.0 на WordPress 7.1.5 с активным Bisclet и проверками времени исполнения выдал 0 ошибок и 25 предупреждений. Девять относятся к прямым обращениям к собственным таблицам, восемь — к отсутствию кеша для этих операций, шесть — к параметрам выбора вкладки, страницы, поискового фильтра и предпросмотра. Запись настроек и экспорт проверяют права и nonce. Ещё два предупреждения касаются загрузки CSS и JS баннера на публичных страницах. Кнопка изменения согласия доступна посетителю в подвале сайта.
- На WordPress 6.5 с PHP 8.0.30 и WordPress 7.1.5 с PHP 8.5.0 архив установился и активировался. На каждой связке прошли все 29 серверных проверок и открылись три вкладки админки.
- Код из ZIP прошёл 27 тестов в Chromium. В отдельном браузерном прогоне на WordPress 7.1.5 проверены отказ, разрешение аналитики, отзыв, журнал и содержимое выгруженного CSV. Загрузчик Метрики был подменён локально.

## После одобрения

Скопируйте содержимое папки `bisclet/` из одобренного ZIP в SVN `trunk/`. Создайте тег `tags/0.1.2/` из той же версии. Два снимка из `wordpress-org-assets/` предназначены для верхнеуровневой SVN-папки `assets/`. Нумерация соответствует разделу Screenshots в `readme.txt`. [Руководство по SVN](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/)

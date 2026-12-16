# Changelog

## 3.0.0 — 2026-12-16

First release as a package, extracted from WQ-Invoices (`App\Libraries\Pdf\Page2Pdf`, 2.0.0).

- Namespace `Page2Pdf\Client`; PHP 8.1+ (was 8.3: the readonly classes are now classes with readonly properties).
- HTTP is sent through a `Transport` (`Page2Pdf\Client\Transport`): `CurlTransport` (the default, the 2.0.0 behaviour), `Psr18Transport` for any PSR-18 client, or your own. Pass it as the constructor's `transport:`. `verifyTls` and `caBundle` configure the default transport only.
- `autoload.php` for projects without Composer.
- User-Agent `page2pdf-php-client/3.0.0`.

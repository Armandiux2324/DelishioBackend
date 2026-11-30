<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Configuración de Delishio

El acceso opcional con Google es exclusivo de Clientes. Después del pull ejecuta
`composer install`, `php artisan migrate` y `php artisan optimize:clear`.
`GOOGLE_CLIENT_ID` permite reemplazar el identificador público configurado para
Delishio; no se necesita Client Secret. Registra el origen real de la PWA en
Google Auth Platform (por ejemplo `http://localhost`, `http://localhost:4200` y
`https://delishio.com`), sin rutas. El flujo utiliza el botón oficial y callback
JavaScript, sin URI de redirección. No agregues APIs de Google a la caché PWA.

Las cuentas existentes confirman su contraseña antes de vincular el identificador
Google; nunca se vinculan solo por coincidencia de correo. Las cuentas nuevas
completan nombre, teléfono y contraseña (alias opcional), conservando ambos métodos
de acceso. Gmail y Workspace verificados permiten verificar el correo; los demás
dominios conservan el OTP de correo. Se respetan 2FA, bajas y cuentas inactivas.
Los desafíos y tickets duran 5 minutos y son de un solo uso. Laravel necesita
acceso HTTPS a `www.googleapis.com` para verificar las firmas con claves cacheadas.
Si hay CSP, permite el SDK `https://accounts.google.com/gsi/client` y las fuentes
de Google Identity Services según su documentación oficial. No se solicita acceso
a Drive, Calendar ni otros datos de Google.

Después de actualizar, ejecuta `php artisan migrate` y `php artisan storage:link`.
Configura `APP_URL` con la URL pública del backend: los logos PNG/JPG (máximo 2 MB)
se guardan en `storage/app/public/logos/{id}-{nombre}/` y se publican mediante
`public/storage`. Su URL queda en `restaurants.logo_url`.
La configuración admite JSON con PATCH, o archivos con POST multipart usando
`_method=PATCH` y el campo `logo`. El horario usa `HH:mm - HH:mm` (también admite
cierre después de medianoche).

La migración de puntos a BIGINT revisa primero saldos, movimientos y puntos de
pedidos anticipados. Si encuentra fracciones, valores negativos o fuera de rango,
se detiene indicando tabla e ID, sin redondear ni modificar esos datos. Revisa
esos registros antes de continuar; no los redondees automáticamente. Ejecuta
la migración con la aplicación en mantenimiento y los workers detenidos para
evitar escrituras durante la revisión y el cambio de columnas.

Con lealtad habilitada, factor y valor de canje son positivos e independientes,
y `factor / valor_de_canje < 1`. Se conservan al deshabilitarla. Los puntos
ganados se redondean hacia abajo a enteros y el descuento por canje hacia abajo
al centavo. Cambiar el valor de canje afecta también a los puntos ya acumulados.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

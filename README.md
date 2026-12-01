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

## Stripe Connect: comenzar desde cero

Delishio usa Accounts v2 para crear, recuperar y consultar cuentas y generar enlaces
de alta. Los cobros directos y reembolsos continúan con PaymentIntents de Payments v1
en la cuenta conectada de cada restaurante. `acct_...`
es su identificador técnico, no una clave ni un número bancario. Ya no se edita
manualmente. El Admin configura Stripe desde Configuración y el Super Admin desde
la edición del restaurante. Stripe recopila los datos fiscales y bancarios en su
formulario seguro, con dashboard completo para el restaurante.

1. Crea la cuenta de Delishio en https://dashboard.stripe.com/register usando su país
   legal real. Habilita Connect y configura la plataforma y su marca. Empieza en un
   sandbox/entorno de pruebas. No pidas claves API a los restaurantes.
2. Configura el `.env` del backend con claves del mismo entorno (nunca en Git):

   ```dotenv
   APP_URL=http://localhost:8000
   FRONTEND_URL=http://localhost:4200
   STRIPE_SECRET_KEY=sk_test_...
   STRIPE_PUBLISHABLE_KEY=pk_test_...
   STRIPE_CONNECT_WEBHOOK_SECRET=whsec_...
   STRIPE_LIVEMODE=false
   ```

   APP_URL apunta al backend y sus logos; FRONTEND_URL a la PWA.
3. Instala Stripe CLI, ejecuta `stripe login` en ese entorno y deja corriendo:

   ```bash
   stripe listen --events payment_intent.amount_capturable_updated,payment_intent.succeeded,payment_intent.canceled --forward-connect-to http://localhost:8000/api/v1/stripe/webhook
   ```

   Copia el `whsec_...` que imprime en el `.env`. Es la firma del webhook local,
   distinta de la clave secreta API.
4. Ejecuta `php artisan optimize:clear` y `php artisan storage:link`. Mantén
   `php artisan schedule:work` para reconciliar cobros y reembolsos; si tu cola no
   es sync, arranca también su worker. Inicia backend y PWA normalmente.
5. En Admin → Configuración → Stripe, elige el país legal del restaurante (US/MX)
   y abre Configurar. Completa el alta en Stripe. Al volver, Delishio consulta el
   estado real: el retorno no implica aprobación. Deben estar habilitados cobros,
   transferencias bancarias y tarjetas. Actualiza el estado si siguen pendientes.
   Continuar el alta reutiliza la cuenta existente. El dashboard de Stripe permite
   gestionar el banco y datos fiscales. El Super Admin dispone del mismo flujo.
6. Prueba un pedido para llevar del Cliente, con caja e inventario disponibles,
   usando `4242 4242 4242 4242`, vencimiento futuro y CVC de tres dígitos. Nunca
   uses tarjetas reales en pruebas. Los webhooks/reconciliación validan existencias
   y capturan el pago autorizado. La tarjeta registrada por el Mesero corresponde
   a una terminal externa; no es una integración de Stripe Terminal.

### Producción y seguridad

El país admitido depende del país legal y habilitación de Connect de la plataforma;
USD/MXN no determina el país legal. No presupongas compatibilidad entre países.
Activa plataforma y cuentas según Stripe. Usa HTTPS, claves live, STRIPE_LIVEMODE=true
 y un destino de **eventos de cuentas conectadas** en
`https://TU_BACKEND/api/v1/stripe/webhook`, con su secreto de firma, para:
`payment_intent.amount_capturable_updated`, `payment_intent.succeeded` y
`payment_intent.canceled`. Configura el scheduler en el servidor.

Mantén separados datos/cuentas de pruebas y producción. No reemplaces manualmente
la cuenta de un restaurante con pagos en curso. Un cobro directo ingresa al saldo
Stripe del restaurante; el abono a su banco depende de su calendario y elegibilidad.
El vínculo recuperable de nuevas cuentas se firma con APP_KEY; si la rotas conserva
las anteriores en APP_PREVIOUS_KEYS conforme a Laravel. Los enlaces de alta son
privados, temporales y requieren sesión en Delishio para generarse.

Postman: Restaurant / Super Admin y Settings / Admin, subcarpetas Stripe Connect TEST.
Habilita `run_stripe_tests=true` después de configurar el servidor. El GET guarda el
ID de cuenta; abre manualmente en navegador la URL del POST y vuelve a consultar.

No se necesita STRIPE_SUPPRESS_NOTICES ni recrear las cuentas conectadas existentes.
Se conserva su identificador y se consulta mediante v2. Una cuenta recién creada con
v1 puede tardar hasta diez minutos en estar disponible en v2; espera y reintenta si
Stripe aún no la encuentra. No borres el ID ni crees otra cuenta manualmente.

El estado se consulta al abrir Configuración, al actualizarlo y antes de emitir un
pago; no depende de eventos de cuenta almacenados. El webhook actual recibe los
tres eventos snapshot de PaymentIntent indicados arriba. No envíes eventos thin
de Accounts v2 a ese endpoint: no se consumen en este flujo.

Si devuelve 503, revisa el mensaje y el log stripe_request_failed: guarda código,
estado HTTP e ID de solicitud, sin incluir claves ni el diagnóstico privado. Los
errores de permisos, alta de Connect y países muestran indicaciones específicas.
Una clave restringida debe tener acceso a Accounts v2, Account Links, cuentas
conectadas, PaymentIntents y reembolsos para las operaciones utilizadas.

Fuentes: [alta alojada v2](https://docs.stripe.com/connect/saas/tasks/onboard),
[migración a v2](https://docs.stripe.com/connect/accounts-v2/migrate-integration),
[cobros directos](https://docs.stripe.com/connect/direct-charges),
[pruebas](https://docs.stripe.com/testing).

### Listener local en Windows y scheduler

En PowerShell, desde el backend, ejecuta `pwsh -File scripts/stripe-listen.ps1`.
Requiere PHP, Stripe CLI y PowerShell 7 en PATH. El script usa exclusivamente
STRIPE_SECRET_KEY de pruebas del .env, sin ponerla en argumentos ni imprimirla;
no depende del sandbox elegido por stripe login. Sincroniza el secreto del webhook
local y mantiene la escucha de los tres eventos de pago. No lo uses en producción.

Después de cambiar claves o firma reinicia `php artisan schedule:work`, los workers
y el backend: los procesos abiertos pueden conservar variables del entorno anterior.
Mantén listener y scheduler abiertos durante el desarrollo. En producción, configura
el destino HTTPS de eventos conectados en Stripe y cron cada minuto para
`php artisan schedule:run` desde la carpeta del proyecto. El listener CLI no sustituye
ese destino de producción. No se requiere ejecutar payments:reconcile a mano.

Los fallos del comando indican el ID de pago sin imprimir datos bancarios; el scheduler
guarda su salida en storage/logs/payments-reconcile.log. laravel.log conserva la
excepción y el código/ID de solicitud de Stripe. Si CLI escucha otra cuenta, el webhook
no llegará aunque el secreto de firma coincida.

Prueba del listener sin red: `pwsh -File tests/StripeListenerTest.ps1`.

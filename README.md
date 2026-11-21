<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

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

## Huawei MA5800 OLT dashboard

The authenticated `huwaiedashboard` route polls the Huawei OLT using SNMPv2c and the Huawei GPON OID tables. Configure the new Huawei-only settings in `.env`; do not reuse the settings for another OLT:

```dotenv
HUAWEI_OLT_ACCESS_TECHNOLOGY=GPON
HUAWEI_OLT_SNMP_HOST=192.0.2.10
HUAWEI_OLT_SNMP_PORT=161
HUAWEI_OLT_SNMP_COMMUNITY=your-read-only-community
HUAWEI_OLT_SNMP_WRITE_COMMUNITY=your-write-community
```

Set `HUAWEI_OLT_ACCESS_TECHNOLOGY=EPON` for an EPON deployment. The PHP SNMP extension must be enabled, and the OLT must allow SNMP polling from the application server. Connected ONTs are derived from the Huawei ONT run-status table. The active PON count means PON interfaces with at least one online ONT.

Service-port edits and deletes use the separate `HUAWEI_OLT_SNMP_WRITE_COMMUNITY`; do not reuse the read-only community unless the OLT is explicitly configured that way. Since this OLT rejects in-place VLAN/user-VLAN SETs and SNMP row creation, edits delete the existing row via SNMP, update the ONT line/service profile IDs from the selected template via CLI, and recreate the service port through the proven CLI command. Single-VLAN profiles determine the VLAN automatically; trunk edits retain the existing service VLAN. When adding service ports, Automatic numbering lets the OLT assign IDs; Manual numbering accepts an unused starting ID, and a trunk profile uses that ID plus the next three consecutive IDs. This may interrupt other services on the ONT, uses the OLT's traffic defaults, and does not preserve the old description. The submitted service-port ID must match the selected PON and ONT for edit/delete operations. Configure the write community only in the server environment, not in source control or chat.

SNMP polling does not retrieve the OLT's historical event log. To show recent device events, configure the OLT to send syslog to the application server's UDP port (`HUAWEI_OLT_SYSLOG_PORT`, default `5514`) and run `php artisan huawei-olt:listen` as a supervised long-running process. Allow that UDP port through the server firewall. Received messages are kept in `storage/logs/huawei-olt-syslog.log`.

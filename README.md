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

SNMP polling does not retrieve the OLT's historical event log. The Logs page can display existing syslog records from `storage/logs/huawei-olt-syslog.log`; set `TPLINK_OLT_SYSLOG_SOURCE_IP` and `HUAWEI_OLT_SYSLOG_SOURCE_IP` to your OLT sender addresses (defaults: `192.168.1.40` and `192.168.1.50`). This page no longer manages an NSSM syslog service on UDP 514. It labels entries by sender IP and supports text/source and Critical, Errors, Warnings, Success, Informational, and combined Success + Critical filters, with pagination.

On the MA5800-X2, `syslog ?` lists local syslog controls, not a remote destination. The remote receiver uses `loghost`:

```text
loghost add <SERVER_IP> <LOGHOST_NAME>
loghost activate name <LOGHOST_NAME>
```

Your CLI help shows options for facility, severity, transport, and VPN instance, but no destination-port option. The OLT therefore uses its default syslog port, UDP 514; leave the optional `transport tcp` setting unset because this app receives UDP. Add and activate the receiver with the commands below, replacing the server IP and loghost name:

```text
loghost add <SERVER_IP> <LOGHOST_NAME>
loghost activate name <LOGHOST_NAME>
```

The Logs page continues to show existing syslog records from the configured log file. It no longer provides controls for an NSSM service on UDP 514; only the separate UDP 162 SNMP trap service has page controls.

### Huawei SNMP traps

SNMP traps are separate from syslog; the application does not convert syslog messages into traps. The OLT must send native notifications to the server. Configure `HUAWEI_OLT_SNMP_TRAP_HOST=0.0.0.0` and `HUAWEI_OLT_SNMP_TRAP_PORT=162` only if you need to override the defaults. The receiver currently decodes SNMPv1 and SNMPv2c traps. Current MA5800-X2 packets use the model OID `1.3.6.1.4.1.2011.2.317` as the trap OID and repeat it for vendor payload fields. The decoder recognizes observed ONT online/offline, ONT line-profile, WAN profile and service-port configuration audits, UNI Ethernet link, login/logout, SSH probe, configuration-save, Signal Degrade, optical warning, Low Rx Optical Power, major board hardware alarm, and Ethernet/uplink warning payloads. ONT line-profile audit entries include profile ID, ONT/PON, T-CONT, GEM port, DBA profile, and NMS address; successful results are categorized as success. Successful ONT WAN profile audit events include ONT/PON, WAN index, profile names, and the NMS address. Service-port audit events include the service-port number, VLAN, description, ONT/service index, GEM port, and NMS address; a reported NMS IP of `0.0.0.0` is labeled as an SNMP/internal OLT process, and the raw PON identifier is retained as undecoded. The observed Ethernet/uplink warning includes frame/slot/port, sub-event, peer IP, and board; its precise fault is not inferred without a matching MIB. Board hardware alarms include the board model and frame/slot and are categorized as critical. UNI and ONT events include the matching Huawei ONT database description when present. Duplicate VTY session traps are omitted in favor of their corresponding login/logout audit events. When an ONT online hardware report (`5=54`) arrives, its vendor, model, trimmed firmware version, hardware version, and product type are synced into the Huawei ONT inventory; vendor ID `2011` is stored as `Huawei`. Run `php artisan migrate` to add these inventory columns. Selected routine state notifications are labeled informationally, and unrecognized payloads retain ordered fields rather than guessed meanings. The decoder also labels GPON slot 2 interface indexes using a [community mapping table](https://github.com/alexlansovich/gpon/blob/846714053ddf84b218f0ce71c84e8c3aa5c9967a/install/gpon_git.sql) and renders 32-bit integers that contain four printable ASCII bytes. Huawei login audit and pre-authentication failure events include decoded client IP addresses. The model OID identifies the MA5800-X2, not a particular alarm; a MIB matching the OLT software is required to decode other vendor fields.

ONT auto-find discovery traps, including the `5=69` extended detail report, are formatted with the reported GPON port, serial number or vendor, model, and MAC address or LOID identifier when provided. Password varbinds are redacted before trap varbinds are persisted and are not included in formatted messages.

ONT registration event `5=675` is decoded using its shifted PON, ONT ID, vendor, model, and firmware fields; it formats an online event and updates the ONT inventory status and hardware details.

ONT provisioning audit traps (`5=83`) distinguish operation type `1` (ONT added), `2` (WAN configuration applied), and `3` (WAN entry removed). ONT additions include the line/service profiles; `0.0.0.0` is labeled as an SNMP/internal OLT source. These completed operations are categorized as success.

Install the separate receiver service from an elevated PowerShell prompt:

```powershell
.\tools\install-huawei-olt-snmp-trap-service.ps1
```

The service is named `RadiHuaweiOltSnmpTrap`, writes received traps to `storage/logs/huawei-olt-snmp-traps.log`, and has separate start/stop controls on Huawei OLT → Logs. Allow inbound UDP 162 from the OLT management address only. For example, from elevated PowerShell, replace the placeholder with the OLT's source IP:

```powershell
New-NetFirewallRule -DisplayName "Huawei OLT SNMP Traps UDP 162" -Direction Inbound -Protocol UDP -LocalPort 162 -RemoteAddress <OLT_MANAGEMENT_IP> -Action Allow
```

The following MA5800 example configures SNMPv2c traps to the application server. Replace both IPs and the community placeholder. SNMPv2c sends the community in clear text, so use a dedicated community and restrict the network/firewall accordingly. These forms follow a [MA5800-X15 setup example](https://www.thunder-link.com/how-to-add-huawei-olt-on-u2000-nms/) and can vary by software release; confirm each branch with the MA5800-X2 CLI's `?` help before applying:

```text
snmp-agent sys-info version v2c
snmp-agent target-host trap-hostname RadiLogs address <SERVER_IP> udp-port 162 trap-paramsname RadiTrap
snmp-agent target-host trap-paramsname RadiTrap v2c securityname <TRAP_COMMUNITY>
snmp-agent trap enable standard
save
```

If traps need a specific source interface, first check `snmp-agent trap source ?` and configure the interface used to route to the server. Do not remove the existing `loghost` configuration; syslog on UDP 514 and SNMP traps on UDP 162 can run side by side if both receivers are enabled. Verify the destination and trap-enable configuration with the matching `display snmp-agent` commands supported by your release.

# PRM Hosting

Hosting bridge for nginx-egg servers: domain/aliases, SSL hooks, WordPress helper, cron, site firewall, log browser, Composer jobs, edge nginx Host→allocation sync.

Client routes under `/api/client/extensions/prmhosting/servers/{server}/hosting/` (`stack`, `domains`, `ssl`, `wordpress`, `cron`, `firewall`, `logs`, `composer`). UI paths: `/hosting-logs`, `/hosting-firewall`, `/hosting-composer`.

## Install

```bash
blueprint -install prmhosting
```

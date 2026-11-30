# PRM Hosting

Hosting bridge for nginx-egg servers: domain/aliases, SSL hooks, WordPress helper, cron, site firewall, log browser, Composer jobs, edge nginx Host→allocation sync.

Client routes under `/api/client/extensions/prmhosting/servers/{server}/hosting/` (`stack`, `domains`, `ssl`, `wordpress`, `cron`, `cron/run`, `cron/status`, `firewall`, `logs`, `composer`). UI paths: `/hosting-logs`, `/hosting-cron`, `/hosting-firewall`, `/hosting-composer`.

**Hosting Cron** manages scheduled jobs for the site.

## Install

```bash
blueprint -install prmhosting
```

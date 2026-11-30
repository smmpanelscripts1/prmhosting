<?php

namespace PrmHosting;

require_once __DIR__ . '/EdgeRouter.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Services\Databases\DatabaseManagementService;
use Throwable;

class HostingService
{
    public static function envMap(Server $server): array
    {
        // Avoid Server::variables eager-load join quirks ($this->id in closure).
        $rows = DB::table('egg_variables as ev')
            ->leftJoin('server_variables as sv', function ($join) use ($server) {
                $join->on('sv.variable_id', '=', 'ev.id')
                    ->where('sv.server_id', '=', $server->id);
            })
            ->where('ev.egg_id', $server->egg_id)
            ->select(['ev.env_variable', 'ev.default_value', 'sv.variable_value'])
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $key = (string) $row->env_variable;
            if ($key === '') {
                continue;
            }
            $out[$key] = (string) (($row->variable_value !== null && $row->variable_value !== '')
                ? $row->variable_value
                : ($row->default_value ?? ''));
        }

        return $out;
    }

    public static function setEnv(Server $server, string $envKey, string $value): void
    {
        $eggVar = DB::table('egg_variables')
            ->where('egg_id', $server->egg_id)
            ->where('env_variable', $envKey)
            ->first();
        if (!$eggVar) {
            return;
        }
        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $eggVar->id],
            ['variable_value' => $value]
        );
    }

    public static function stack(Server $server): array
    {
        $env = self::envMap($server);
        $domain = (string) ($env['CERTBOT_DOMAIN'] ?? $env['PRIMARY_DOMAIN'] ?? '');
        $ssl = [
            'enabled' => in_array((string) ($env['CERTBOT_STATUS'] ?? '0'), ['1', 'true', 'True'], true),
            'domain' => $domain,
            'email' => (string) ($env['CERTBOT_EMAIL'] ?? ''),
            'staging' => in_array((string) ($env['CERTBOT_STAGING'] ?? '0'), ['1', 'true'], true),
            'status_file' => null,
        ];
        try {
            $files = app(DaemonFileRepository::class)->setServer($server);
            if ($domain !== '') {
                try {
                    $ssl['status_file'] = $files->getContent('/.prmhosting/ssl-status.json', 65536);
                } catch (Throwable $e) {
                    $ssl['status_file'] = null;
                }
            }
        } catch (Throwable $e) {
            // Wings offline — still return env snapshot.
        }

        $domCfg = EdgeRouter::resolveDomains($server);

        $mail = ['available' => false, 'active' => false];
        try {
            $mailLib = '/blueprint_extensions/prmmail/lib/Settings.php';
            if (!class_exists(\PrmMail\Settings::class) && is_file($mailLib)) {
                require_once $mailLib;
            }
            if (class_exists(\PrmMail\Settings::class)) {
                $mail = [
                    'available' => true,
                    'active' => \PrmMail\Settings::isActive(),
                    'mode' => \PrmMail\Settings::get()['mode'] ?? 'relay',
                ];
            }
        } catch (Throwable $e) {
            $mail = ['available' => false, 'active' => false];
        }

        return [
            'server' => [
                'id' => $server->id,
                'uuid' => $server->uuid,
                'uuidShort' => $server->uuidShort,
                'name' => $server->name,
                'status' => $server->status,
            ],
            'php_version' => (string) ($env['PHP_VERSION'] ?? ''),
            'php_enabled' => in_array((string) ($env['PHP_STATUS'] ?? '1'), ['1', 'true'], true),
            'wordpress_flag' => in_array((string) ($env['WORDPRESS'] ?? '0'), ['1', 'true'], true),
            'cron_enabled' => in_array((string) ($env['CRON_STATUS'] ?? '0'), ['1', 'true'], true),
            'cron_file' => (string) ($env['CRON_CONFIG_FILE'] ?? '/home/container/crontab'),
            'domain' => $domain,
            'aliases' => $domCfg['aliases'],
            'auto_www' => $domCfg['auto_www'],
            'hosts' => EdgeRouter::expandHosts($domain, $domCfg['aliases'], $domCfg['auto_www']),
            'ssl' => $ssl,
            'mail' => $mail,
            'limits' => [
                'memory' => (int) $server->memory,
                'disk' => (int) $server->disk,
                'cpu' => (float) $server->cpu,
            ],
            'feature_limits' => [
                'databases' => (int) $server->database_limit,
                'backups' => (int) $server->backup_limit,
            ],
        ];
    }

    /**
     * @param list<string>|string|null $aliases
     */
    public static function setDomain(
        Server $server,
        string $domain,
        string $email = '',
        array|string|null $aliases = null,
        ?bool $autoWww = null
    ): array {
        $domain = strtolower(trim($domain));
        self::setEnv($server, 'CERTBOT_DOMAIN', $domain);
        self::setEnv($server, 'PRIMARY_DOMAIN', $domain);
        if ($email !== '') {
            self::setEnv($server, 'CERTBOT_EMAIL', $email);
        }
        self::setEnv($server, 'CERTBOT_STATUS', '1');

        $slug = 's' . preg_replace('/[^a-zA-Z0-9_-]/', '', $server->uuidShort);
        $prev = EdgeRouter::getDomainConfig($slug);
        $aliasList = $aliases === null
            ? EdgeRouter::parseAliasList($prev['aliases'] ?? [])
            : EdgeRouter::parseAliasList($aliases);
        $aliasList = array_values(array_filter($aliasList, static fn ($a) => $a !== $domain));
        $www = $autoWww === null
            ? (array_key_exists('auto_www', $prev) ? (bool) $prev['auto_www'] : true)
            : $autoWww;

        EdgeRouter::putDomainConfig($slug, [
            'primary' => $domain,
            'aliases' => $aliasList,
            'auto_www' => $www,
            'updated_at' => time(),
        ]);

        self::writeMeta($server, [
            'domain' => $domain,
            'aliases' => $aliasList,
            'auto_www' => $www,
            'email' => $email,
            'updated_at' => time(),
        ]);

        $fresh = $server->fresh(['variables', 'allocation']);
        $edge = [];
        try {
            $edge = EdgeRouter::syncServer($fresh);
        } catch (Throwable $e) {
            $edge = ['ok' => false, 'error' => $e->getMessage()];
        }
        $stack = self::stack($fresh);
        $stack['edge'] = $edge;

        return $stack;
    }

    public static function requestSsl(Server $server, bool $force = false): array
    {
        $env = self::envMap($server);
        $domain = (string) ($env['CERTBOT_DOMAIN'] ?? '');
        if ($domain === '') {
            throw new \InvalidArgumentException('Domain ayarlı değil.');
        }
        self::setEnv($server, 'CERTBOT_STATUS', '1');
        if ($force) {
            self::setEnv($server, 'CERTBOT_FORCE_RENEWAL', '1');
        }
        $payload = [
            'action' => $force ? 'renew' : 'issue',
            'domain' => $domain,
            'requested_at' => time(),
            'note' => 'Restart server to apply Certbot module (egg).',
        ];
        self::writeFile($server, '/.prmhosting/ssl-status.json', json_encode($payload, JSON_PRETTY_PRINT));

        return $payload;
    }

    public static function getCron(Server $server): array
    {
        $env = self::envMap($server);
        $path = (string) ($env['CRON_CONFIG_FILE'] ?? '/home/container/crontab');
        $path = self::normalizePath($path);
        $content = '';
        $exists = false;
        try {
            $content = (string) app(DaemonFileRepository::class)->setServer($server)->getContent($path, 256000);
            $exists = true;
        } catch (Throwable $e) {
            $content = '';
        }

        $manual = self::getCronManualStatus($server);
        $logTail = '';
        try {
            $logTail = (string) app(DaemonFileRepository::class)->setServer($server)->getContent('/logs/cron.log', 48000);
            if (strlen($logTail) > 12000) {
                $logTail = substr($logTail, -12000);
            }
        } catch (Throwable $e) {
            $logTail = '';
        }

        return [
            'path' => $path,
            'exists' => $exists,
            'enabled' => in_array((string) ($env['CRON_STATUS'] ?? '0'), ['1', 'true'], true),
            'content' => $content,
            'lines' => self::parseCronLines($content),
            'manual' => $manual,
            'log_tail' => $logTail,
            'note' => 'Nginx egg crontab — panel Schedules ile aynı şey değil.',
        ];
    }

    public static function putCron(Server $server, string $content, bool $enable = true): array
    {
        $env = self::envMap($server);
        $path = self::normalizePath((string) ($env['CRON_CONFIG_FILE'] ?? '/home/container/crontab'));
        self::writeFile($server, $path, $content);
        self::setEnv($server, 'CRON_STATUS', $enable ? '1' : '0');
        self::setEnv($server, 'CRON_CONFIG_FILE', $path);

        return self::getCron($server->fresh(['variables']));
    }

    /**
     * @return list<array{index:int,type:string,raw:string,minute?:string,hour?:string,dom?:string,month?:string,dow?:string,command?:string}>
     */
    public static function parseCronLines(string $content): array
    {
        $out = [];
        $rows = preg_split("/\r\n|\n|\r/", $content) ?: [];
        foreach ($rows as $i => $raw) {
            $trim = trim($raw);
            if ($trim === '') {
                $out[] = ['index' => $i, 'type' => 'empty', 'raw' => $raw];
                continue;
            }
            if (str_starts_with($trim, '#')) {
                $out[] = ['index' => $i, 'type' => 'comment', 'raw' => $raw];
                continue;
            }
            $parts = preg_split('/\s+/', $trim, 6);
            if (!is_array($parts) || count($parts) < 6) {
                $out[] = ['index' => $i, 'type' => 'invalid', 'raw' => $raw];
                continue;
            }
            $out[] = [
                'index' => $i,
                'type' => 'job',
                'raw' => $raw,
                'minute' => $parts[0],
                'hour' => $parts[1],
                'dom' => $parts[2],
                'month' => $parts[3],
                'dow' => $parts[4],
                'command' => $parts[5],
            ];
        }

        return $out;
    }

    /**
     * Queue a one-shot cron command (egg cron-engine picks up .prmhosting/cron-manual.req).
     *
     * @return array{ok:bool,run_id:string,command:string,status:string,hint?:string}
     */
    public static function runCronNow(Server $server, ?int $lineIndex = null, ?string $command = null): array
    {
        $cron = self::getCron($server);
        $cmd = trim((string) $command);
        if ($cmd === '' && $lineIndex !== null) {
            foreach ($cron['lines'] as $line) {
                if ((int) ($line['index'] ?? -1) === $lineIndex && ($line['type'] ?? '') === 'job') {
                    $cmd = (string) ($line['command'] ?? '');
                    break;
                }
            }
        }
        if ($cmd === '') {
            throw new \InvalidArgumentException('Çalıştırılacak cron komutu yok.');
        }
        if (preg_match('/(^|\s)(rm\s+-rf\s+\/\s*$|dd\s+if=|mkfs\.|:\(\)\{)/', $cmd)) {
            throw new \InvalidArgumentException('Komut güvenlik kontrolünden geçmedi.');
        }

        $runId = bin2hex(random_bytes(8));
        try {
            $files = app(DaemonFileRepository::class)->setServer($server);
            try {
                $files->createDirectory('/.prmhosting', '/');
            } catch (Throwable $e) {
            }
            try {
                $files->createDirectory('/logs', '/');
            } catch (Throwable $e) {
            }
        } catch (Throwable $e) {
        }

        self::writeFile($server, '/.prmhosting/cron-manual.status', "queued\n");
        self::writeFile($server, '/.prmhosting/cron-manual.out', '');
        self::writeFile($server, '/.prmhosting/cron-manual.req', $cmd . "\n");

        // Best-effort console kick: runs only if .req still present (cron-engine may consume first).
        $hint = 'Cron motoru ~2 sn içinde alır (CRON_STATUS=1 ve güncel cron-engine).';
        try {
            $wrapper = 'mkdir -p /home/container/.prmhosting /home/container/logs; '
                . 'if [ -f /home/container/.prmhosting/cron-manual.req ]; then '
                . 'CMD=$(cat /home/container/.prmhosting/cron-manual.req); rm -f /home/container/.prmhosting/cron-manual.req; '
                . 'echo running > /home/container/.prmhosting/cron-manual.status; '
                . '{ echo "===== manual run $(date "+%Y-%m-%d %H:%M:%S") ====="; echo "$ $CMD"; } > /home/container/.prmhosting/cron-manual.out; '
                . '/bin/bash -c "$CMD" >> /home/container/.prmhosting/cron-manual.out 2>&1; '
                . 'RC=$?; echo exit:$RC >> /home/container/.prmhosting/cron-manual.out; '
                . 'if [ $RC -eq 0 ]; then echo done:$RC > /home/container/.prmhosting/cron-manual.status; else echo error:$RC > /home/container/.prmhosting/cron-manual.status; fi; '
                . 'fi';
            app(\Pterodactyl\Repositories\Wings\DaemonCommandRepository::class)->setServer($server)->send($wrapper);
            $hint = 'Komut kuyruğa alındı; çıktı birkaç saniye içinde gelir.';
        } catch (Throwable $e) {
            $hint = 'Dosya tetikleyicisi yazıldı (cron-engine). Console gönderilemedi: ' . $e->getMessage();
        }

        return [
            'ok' => true,
            'run_id' => $runId,
            'command' => $cmd,
            'status' => 'queued',
            'hint' => $hint,
        ];
    }

    /**
     * @return array{status:string,output:string,exit_code:?int}
     */
    public static function getCronManualStatus(Server $server): array
    {
        $status = 'idle';
        $output = '';
        $exit = null;
        $files = app(DaemonFileRepository::class)->setServer($server);
        try {
            $status = trim((string) $files->getContent('/.prmhosting/cron-manual.status', 4096));
        } catch (Throwable $e) {
            $status = 'idle';
        }
        try {
            $output = (string) $files->getContent('/.prmhosting/cron-manual.out', 200000);
            if (strlen($output) > 50000) {
                $output = substr($output, -50000);
            }
        } catch (Throwable $e) {
            $output = '';
        }
        if (preg_match('/^(?:done|error):(\d+)/', $status, $m)) {
            $exit = (int) $m[1];
        }

        return [
            'status' => $status !== '' ? $status : 'idle',
            'output' => $output,
            'exit_code' => $exit,
        ];
    }

    public static function firewallDefaults(): array
    {
        return [
            'enabled' => false,
            'mode' => 'allow_all', // allow_all | whitelist | blacklist
            'rules' => [],
            'snippet' => '/nginx/snippets/prm-firewall.conf',
            'meta' => '/.prmhosting/firewall.json',
            'updated_at' => 0,
            'note' => 'Nginx allow/deny — host SecGuard firewall ile karıştırma.',
        ];
    }

    public static function normalizeFirewallIp(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (strpos($raw, '/') !== false) {
            [$net, $bits] = array_pad(explode('/', $raw, 2), 2, '');
            $net = trim($net);
            $bits = (int) $bits;
            if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return ($bits >= 8 && $bits <= 32) ? ($net . '/' . $bits) : null;
            }
            if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return ($bits >= 32 && $bits <= 128) ? ($net . '/' . $bits) : null;
            }

            return null;
        }
        $ip = filter_var($raw, FILTER_VALIDATE_IP);

        return $ip !== false ? $ip : null;
    }

    public static function getFirewall(Server $server): array
    {
        $defaults = self::firewallDefaults();
        try {
            $raw = app(DaemonFileRepository::class)->setServer($server)->getContent($defaults['meta'], 65536);
            $parsed = json_decode((string) $raw, true);
            if (!is_array($parsed)) {
                return $defaults;
            }
            $mode = (string) ($parsed['mode'] ?? 'allow_all');
            if (!in_array($mode, ['allow_all', 'whitelist', 'blacklist'], true)) {
                $mode = 'allow_all';
            }
            $rules = [];
            foreach ((array) ($parsed['rules'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ip = self::normalizeFirewallIp((string) ($row['ip'] ?? ''));
                if ($ip === null) {
                    continue;
                }
                $rules[] = [
                    'ip' => $ip,
                    'note' => mb_substr((string) ($row['note'] ?? ''), 0, 120),
                ];
            }

            return [
                'enabled' => !empty($parsed['enabled']),
                'mode' => $mode,
                'rules' => $rules,
                'snippet' => $defaults['snippet'],
                'meta' => $defaults['meta'],
                'updated_at' => (int) ($parsed['updated_at'] ?? 0),
                'note' => $defaults['note'],
            ];
        } catch (Throwable $e) {
            return $defaults;
        }
    }

    public static function putFirewall(Server $server, array $input): array
    {
        $mode = (string) ($input['mode'] ?? 'allow_all');
        if (!in_array($mode, ['allow_all', 'whitelist', 'blacklist'], true)) {
            $mode = 'allow_all';
        }
        $rules = [];
        $seen = [];
        foreach ((array) ($input['rules'] ?? []) as $row) {
            $rawIp = is_array($row) ? (string) ($row['ip'] ?? '') : (string) $row;
            $ip = self::normalizeFirewallIp($rawIp);
            if ($ip === null || isset($seen[$ip])) {
                continue;
            }
            $seen[$ip] = true;
            $note = is_array($row) ? mb_substr((string) ($row['note'] ?? ''), 0, 120) : '';
            $rules[] = ['ip' => $ip, 'note' => $note];
            if (count($rules) >= 200) {
                break;
            }
        }
        $enabled = !empty($input['enabled']);
        if ($enabled && $mode === 'whitelist' && $rules === []) {
            throw new \InvalidArgumentException('Whitelist boş olamaz — kendini kilitlememek için en az bir IP ekle.');
        }

        $cfg = [
            'enabled' => $enabled,
            'mode' => $mode,
            'rules' => $rules,
            'updated_at' => time(),
        ];
        self::writeFile($server, '/.prmhosting/firewall.json', json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        self::writeFile($server, '/nginx/snippets/prm-firewall.conf', self::renderFirewallSnippet($cfg));
        $includes = self::ensureFirewallIncludes($server);

        $out = self::getFirewall($server);
        $out['includes'] = $includes;
        $out['restart_hint'] = 'Nginx reload için siteyi yeniden başlat (Restart).';

        return $out;
    }

    public static function renderFirewallSnippet(array $cfg): string
    {
        $lines = [
            '# Managed by prmhosting — do not edit by hand',
            '# Site firewall (allow / deny). Empty when disabled or allow_all.',
        ];
        if (empty($cfg['enabled']) || ($cfg['mode'] ?? '') === 'allow_all') {
            $lines[] = '# passthrough';

            return implode("\n", $lines) . "\n";
        }
        $rules = is_array($cfg['rules'] ?? null) ? $cfg['rules'] : [];
        if (($cfg['mode'] ?? '') === 'whitelist') {
            foreach ($rules as $row) {
                $ip = is_array($row) ? (string) ($row['ip'] ?? '') : (string) $row;
                if ($ip !== '') {
                    $lines[] = 'allow ' . $ip . ';';
                }
            }
            $lines[] = 'deny all;';

            return implode("\n", $lines) . "\n";
        }
        // blacklist
        foreach ($rules as $row) {
            $ip = is_array($row) ? (string) ($row['ip'] ?? '') : (string) $row;
            if ($ip !== '') {
                $lines[] = 'deny ' . $ip . ';';
            }
        }

        return implode("\n", $lines) . "\n";
    }

    public static function ensureFirewallIncludes(Server $server): array
    {
        $needle = 'nginx/snippets/prm-firewall.conf';
        $includeLine = 'include /home/container/nginx/snippets/prm-firewall.conf;';
        $touched = [];
        $files = app(DaemonFileRepository::class)->setServer($server);
        $candidates = [];
        try {
            $listing = $files->getDirectory('/nginx/conf.d');
            foreach ((array) $listing as $row) {
                $name = is_array($row) ? (string) ($row['name'] ?? '') : '';
                if ($name !== '' && str_ends_with($name, '.conf') && !str_contains($name, '.example')) {
                    $candidates[] = '/nginx/conf.d/' . $name;
                }
            }
        } catch (Throwable $e) {
            $candidates = ['/nginx/conf.d/default.conf'];
        }
        if ($candidates === []) {
            $candidates = ['/nginx/conf.d/default.conf'];
        }
        foreach ($candidates as $path) {
            try {
                $content = (string) $files->getContent($path, 512000);
            } catch (Throwable $e) {
                continue;
            }
            if (str_contains($content, $needle)) {
                $touched[] = ['path' => $path, 'status' => 'already'];
                continue;
            }
            // Insert after real_ip_recursive or charset, else after opening server {
            $insert = "\n    " . $includeLine . "\n";
            if (preg_match('/real_ip_recursive\s+on\s*;/', $content)) {
                $content = preg_replace('/real_ip_recursive\s+on\s*;/', '$0' . $insert, $content, 1);
            } elseif (preg_match('/charset\s+utf-8\s*;/', $content)) {
                $content = preg_replace('/charset\s+utf-8\s*;/', '$0' . $insert, $content, 1);
            } elseif (preg_match('/server\s*\{/', $content)) {
                $content = preg_replace('/server\s*\{/', '$0' . $insert, $content, 1);
            } else {
                $content .= "\n" . $includeLine . "\n";
            }
            self::writeFile($server, $path, $content);
            $touched[] = ['path' => $path, 'status' => 'patched'];
        }

        return $touched;
    }

    public static function installWordpress(Server $server, ?string $dbName = null): array
    {
        $files = app(DaemonFileRepository::class)->setServer($server);
        $hasWp = false;
        try {
            $listing = $files->getDirectory('/www');
            foreach ($listing as $row) {
                $name = is_array($row) ? ($row['name'] ?? '') : '';
                if ($name === 'wp-config.php' || $name === 'wp-load.php') {
                    $hasWp = true;
                    break;
                }
            }
        } catch (Throwable $e) {
            // www may not exist yet
        }

        if (!$hasWp) {
            // Trigger by setting WORDPRESS=1 and writing marker; actual files need reinstall or manual pull.
            self::setEnv($server, 'WORDPRESS', '1');
            self::setEnv($server, 'PHP_STATUS', '1');
            self::writeFile($server, '/.prmhosting/wordpress-pending.json', json_encode([
                'pending' => true,
                'at' => time(),
                'hint' => 'Reinstall server or upload WP; config will be written when DB is ready.',
            ], JSON_PRETTY_PRINT));
        }

        $db = self::ensureDatabase($server, $dbName ?: 'wp');
        $cfg = self::buildWpConfig($db);
        try {
            self::writeFile($server, '/www/wp-config.php', $cfg);
        } catch (Throwable $e) {
            // Store for later
            self::writeFile($server, '/.prmhosting/wp-config.php.pending', $cfg);
        }

        return [
            'wordpress_detected' => $hasWp,
            'database' => $db,
            'wp_config_written' => true,
            'note' => $hasWp
                ? 'wp-config.php updated'
                : 'WORDPRESS=1 set; reinstall server to fetch WP core, or upload files. Config written/pending.',
        ];
    }

    public static function ensureDatabase(Server $server, string $shortName = 'wp'): array
    {
        $existing = $server->databases()->first();
        if ($existing) {
            return [
                'id' => $existing->id,
                'database' => $existing->database,
                'username' => $existing->username,
                'password' => decrypt($existing->password),
                'host' => optional($existing->host)->host,
                'port' => optional($existing->host)->port,
                'created' => false,
            ];
        }

        $host = DatabaseHost::query()->first();
        if (!$host) {
            throw new \RuntimeException('Database host tanımlı değil.');
        }
        if ((int) $server->database_limit < 1) {
            $server->database_limit = 1;
            $server->save();
        }

        $unique = DatabaseManagementService::generateUniqueDatabaseName(
            preg_replace('/[^a-z0-9_]/i', '', $shortName) ?: 'wp',
            $server->id
        );
        /** @var DatabaseManagementService $svc */
        $svc = app(DatabaseManagementService::class);
        $model = $svc->create($server, [
            'database' => $unique,
            'remote' => '%',
            'database_host_id' => $host->id,
        ]);

        return [
            'id' => $model->id,
            'database' => $model->database,
            'username' => $model->username,
            'password' => decrypt($model->password),
            'host' => $host->host,
            'port' => $host->port,
            'created' => true,
        ];
    }

    private static function buildWpConfig(array $db): string
    {
        $name = addslashes((string) $db['database']);
        $user = addslashes((string) $db['username']);
        $pass = addslashes((string) $db['password']);
        // Wings containers are on pterodactyl_nw; compose service alias "database" is not
        // resolvable there. Prefer explicit hosting host or the shared network DNS name.
        $rawHost = (string) ($db['host'] ?: '127.0.0.1');
        if ($rawHost === 'database' || $rawHost === '127.0.0.1' || $rawHost === 'localhost') {
            $rawHost = (string) (env('HOSTING_DB_HOST') ?: 'peto-database-1');
        }
        $host = addslashes($rawHost);
        $port = (int) ($db['port'] ?: 3306);
        $hostPort = $port && $port !== 3306 ? "{$host}:{$port}" : $host;
        $keys = [];
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $k) {
            $keys[$k] = Str::random(64);
        }

        $salts = '';
        foreach ($keys as $k => $v) {
            $salts .= "define('{$k}', '{$v}');\n";
        }

        return "<?php\n"
            . "define('DB_NAME', '{$name}');\n"
            . "define('DB_USER', '{$user}');\n"
            . "define('DB_PASSWORD', '{$pass}');\n"
            . "define('DB_HOST', '{$hostPort}');\n"
            . "define('DB_CHARSET', 'utf8mb4');\n"
            . "define('DB_COLLATE', '');\n"
            . $salts
            . "\$table_prefix = 'wp_';\n"
            . "define('WP_DEBUG', false);\n"
            . "if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');\n"
            . "require_once ABSPATH . 'wp-settings.php';\n";
    }

    private static function writeMeta(Server $server, array $meta): void
    {
        try {
            $files = app(DaemonFileRepository::class)->setServer($server);
            try {
                $files->createDirectory('/.prmhosting', '/');
            } catch (Throwable $e) {
            }
            self::writeFile($server, '/.prmhosting/meta.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
        }
    }

    private static function writeFile(Server $server, string $path, string $content): void
    {
        $path = self::normalizePath($path);
        $dir = dirname($path);
        $files = app(DaemonFileRepository::class)->setServer($server);
        if ($dir !== '/' && $dir !== '.' && $dir !== '') {
            try {
                $files->createDirectory(basename($dir), dirname($dir) === '\\' ? '/' : dirname($dir));
            } catch (Throwable $e) {
                try {
                    $files->createDirectory($dir, '/');
                } catch (Throwable $e2) {
                }
            }
        }
        $files->putContent($path, $content);
    }

    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, '/home/container')) {
            $path = substr($path, strlen('/home/container')) ?: '/';
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }

        return $path;
    }
}

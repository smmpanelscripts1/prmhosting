<?php

namespace PrmHosting;

use Pterodactyl\Models\Server;
use Throwable;

/**
 * Host nginx edge: domain (Host) → Wings allocation port on host.docker.internal.
 * Conf dir is shared with peto-edge container (auto-reload).
 */
class EdgeRouter
{
    /** Inside panel container */
    public const CONF_DIR = '/peto-edge/conf.d/sites';
    public const STATE_FILE = '/peto-edge/state.json';

    public static function confDir(): string
    {
        $dir = getenv('PETO_EDGE_CONF_DIR') ?: self::CONF_DIR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public static function available(): bool
    {
        return is_dir(dirname(self::confDir())) || is_dir('/peto-edge');
    }

    /**
     * Unknown Host must not fall through to another site (security default).
     * Written next to site vhosts so the edge nginx include picks it up.
     */
    public static function ensureDefaultDeny(): bool
    {
        if (!self::available()) {
            return false;
        }
        $dir = self::confDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $path = $dir . '/00-default-deny.conf';
        $body = <<<'NGINX'
# Managed by prmhosting EdgeRouter — unknown Host → close (no site content)
server {
    listen 80 default_server;
    server_name _;
    return 444;
}

NGINX;
        $existing = is_file($path) ? (string) @file_get_contents($path) : '';
        if (trim($existing) === trim($body)) {
            return true;
        }

        return @file_put_contents($path, $body) !== false;
    }

    /**
     * @return array{ok:bool,domain:?string,aliases:list<string>,hosts:list<string>,port:?int,file:?string,error?:string,upstream?:string}
     */
    public static function syncServer(Server $server): array
    {
        if (!self::available()) {
            return [
                'ok' => false, 'domain' => null, 'aliases' => [], 'hosts' => [],
                'port' => null, 'file' => null, 'error' => 'edge conf dir yok',
            ];
        }

        self::ensureDefaultDeny();

        $server->loadMissing(['allocation']);
        $cfg = self::resolveDomains($server);
        $domain = $cfg['primary'];
        $aliases = $cfg['aliases'];
        $autoWww = $cfg['auto_www'];
        $port = (int) (optional($server->allocation)->port ?? 0);
        $slug = self::slug($server);

        // Always remove previous file for this server first (domain change / clear).
        self::removeFile($slug);

        if ($domain === '' || $port < 1) {
            self::putDomainConfig($slug, ['primary' => '', 'aliases' => [], 'auto_www' => $autoWww]);
            self::touchState($server, null, $port ?: null, 'removed', []);

            return [
                'ok' => true, 'domain' => null, 'aliases' => [], 'hosts' => [],
                'port' => $port ?: null, 'file' => null,
            ];
        }

        if (!self::validHost($domain)) {
            return [
                'ok' => false, 'domain' => $domain, 'aliases' => $aliases, 'hosts' => [],
                'port' => $port, 'file' => null, 'error' => 'geçersiz domain',
            ];
        }

        $badAlias = null;
        foreach ($aliases as $a) {
            if (!self::validHost($a)) {
                $badAlias = $a;
                break;
            }
        }
        if ($badAlias !== null) {
            return [
                'ok' => false, 'domain' => $domain, 'aliases' => $aliases, 'hosts' => [],
                'port' => $port, 'file' => null, 'error' => 'geçersiz alias: ' . $badAlias,
            ];
        }

        $hosts = self::expandHosts($domain, $aliases, $autoWww);
        $conflict = self::findHostConflict($hosts, $slug);
        if ($conflict !== null) {
            return [
                'ok' => false, 'domain' => $domain, 'aliases' => $aliases, 'hosts' => $hosts,
                'port' => $port, 'file' => null,
                'error' => 'Host çakışması: ' . $conflict['host'] . ' zaten ' . $conflict['slug'] . ' üzerinde',
            ];
        }

        $file = self::confDir() . '/' . $slug . '.conf';
        $names = implode(' ', $hosts);
        $upstream = self::upstreamHost() . ':' . $port;
        $body = self::renderVhost($names, $upstream, $server->uuidShort, $domain, $aliases);
        if (@file_put_contents($file, $body) === false) {
            return [
                'ok' => false, 'domain' => $domain, 'aliases' => $aliases, 'hosts' => $hosts,
                'port' => $port, 'file' => $file, 'error' => 'conf yazılamadı',
            ];
        }
        self::putDomainConfig($slug, [
            'primary' => $domain,
            'aliases' => $aliases,
            'auto_www' => $autoWww,
            'hosts' => $hosts,
            'port' => $port,
            'uuid_short' => $server->uuidShort,
            'updated_at' => time(),
        ]);
        self::touchState($server, $domain, $port, 'synced', $aliases);

        return [
            'ok' => true,
            'domain' => $domain,
            'aliases' => $aliases,
            'hosts' => $hosts,
            'port' => $port,
            'file' => $file,
            'upstream' => $upstream,
            'auto_www' => $autoWww,
        ];
    }

    /**
     * Rebuild all nginx-egg / hosting servers that have a domain.
     *
     * @return array{ok:bool,synced:int,skipped:int,items:array}
     */
    public static function rebuildAll(): array
    {
        self::ensureDefaultDeny();
        $items = [];
        $synced = 0;
        $skipped = 0;
        $servers = Server::query()->with('allocation')->get();
        foreach ($servers as $server) {
            $env = HostingService::envMap($server);
            $domain = trim((string) ($env['CERTBOT_DOMAIN'] ?? $env['PRIMARY_DOMAIN'] ?? ''));
            if ($domain === '') {
                $skipped++;
                continue;
            }
            $r = self::syncServer($server);
            $items[] = ['uuid' => $server->uuidShort, 'name' => $server->name] + $r;
            if (!empty($r['ok']) && !empty($r['file'])) {
                $synced++;
            } else {
                $skipped++;
            }
        }

        return ['ok' => true, 'synced' => $synced, 'skipped' => $skipped, 'items' => $items];
    }

    public static function status(): array
    {
        $vhosts = self::listVhosts();
        $state = null;
        try {
            $raw = @file_get_contents(self::STATE_FILE);
            $state = $raw ? json_decode($raw, true) : null;
        } catch (Throwable $e) {
            $state = null;
        }

        $denyFile = self::confDir() . '/00-default-deny.conf';

        return [
            'available' => self::available(),
            'conf_dir' => self::confDir(),
            'upstream_host' => self::upstreamHost(),
            'default_deny' => is_file($denyFile),
            'vhosts' => array_column($vhosts, 'file'),
            'routes' => $vhosts,
            'count' => count($vhosts),
            'state' => is_array($state) ? $state : new \stdClass(),
            'note' => '',
        ];
    }

    /**
     * @return list<array{file:string,slug:string,server_names:string,upstream:string,domain:?string,uuid_short:?string,bytes:int,mtime:int}>
     */
    public static function listVhosts(): array
    {
        $dir = self::confDir();
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        foreach (glob($dir . '/*.conf') ?: [] as $path) {
            $raw = (string) @file_get_contents($path);
            $names = '';
            $upstream = '';
            $domain = null;
            $uuidShort = null;
            if (preg_match('/server_name\s+([^;]+);/', $raw, $m)) {
                $names = trim(preg_replace('/\s+/', ' ', $m[1]));
            }
            if (preg_match('/proxy_pass\s+http:\/\/([^;]+);/', $raw, $m)) {
                $upstream = trim($m[1]);
            }
            if (preg_match('/#\s*server=(\S+)\s+domain=(\S+)\s+upstream=(\S+)/', $raw, $m)) {
                $uuidShort = $m[1];
                $domain = $m[2];
                if ($upstream === '') {
                    $upstream = $m[3];
                }
            }
            $aliases = [];
            if (preg_match('/#\s*aliases=(.*)$/m', $raw, $m)) {
                $aliases = self::parseAliasList(trim($m[1]));
            }
            $base = basename($path);
            $out[] = [
                'file' => $base,
                'slug' => preg_replace('/\.conf$/', '', $base),
                'server_names' => $names,
                'upstream' => $upstream,
                'domain' => $domain,
                'aliases' => $aliases,
                'uuid_short' => $uuidShort,
                'bytes' => (int) @filesize($path),
                'mtime' => (int) @filemtime($path),
                'body' => $raw,
            ];
        }
        usort($out, static fn ($a, $b) => strcasecmp($a['server_names'], $b['server_names']));

        return $out;
    }

    public static function deleteBySlug(string $slug): bool
    {
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
        if ($slug === '') {
            return false;
        }
        $file = self::confDir() . '/' . $slug . '.conf';
        if (!is_file($file)) {
            return false;
        }

        return @unlink($file);
    }

    public static function readConf(string $slug): ?string
    {
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
        $file = self::confDir() . '/' . $slug . '.conf';
        if (!is_file($file)) {
            return null;
        }

        return (string) file_get_contents($file);
    }

    private static function upstreamHost(): string
    {
        return getenv('PETO_EDGE_UPSTREAM_HOST') ?: 'host.docker.internal';
    }

    private static function slug(Server $server): string
    {
        return 's' . preg_replace('/[^a-zA-Z0-9_-]/', '', $server->uuidShort);
    }

    public static function validHost(string $host): bool
    {
        $host = strtolower(trim($host));

        return $host !== '' && (bool) preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', $host);
    }

    /**
     * @param list<string> $aliases
     * @return list<string>
     */
    public static function expandHosts(string $primary, array $aliases = [], bool $autoWww = true): array
    {
        $hosts = [];
        $add = static function (string $h) use (&$hosts): void {
            $h = strtolower(trim($h));
            if ($h === '' || in_array($h, $hosts, true)) {
                return;
            }
            $hosts[] = $h;
        };

        $add($primary);
        foreach ($aliases as $a) {
            $add((string) $a);
        }

        if ($autoWww) {
            foreach ($hosts as $h) {
                if (str_starts_with($h, 'www.')) {
                    $add(substr($h, 4));
                } else {
                    // Only auto-www for apex-like hosts (one label before TLD chain is fine).
                    $add('www.' . $h);
                }
            }
        }

        return $hosts;
    }

    /**
     * @return list<string>
     */
    public static function parseAliasList(string|array|null $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $parts = preg_split('/[\s,;]+/', (string) $raw) ?: [];
        }
        $out = [];
        foreach ($parts as $p) {
            $p = strtolower(trim((string) $p));
            if ($p === '' || in_array($p, $out, true)) {
                continue;
            }
            $out[] = $p;
        }

        return $out;
    }

    /**
     * Primary + aliases for a server (env + edge domain config file).
     *
     * @return array{primary:string,aliases:list<string>,auto_www:bool}
     */
    public static function resolveDomains(Server $server): array
    {
        $env = HostingService::envMap($server);
        $primary = strtolower(trim((string) ($env['CERTBOT_DOMAIN'] ?? $env['PRIMARY_DOMAIN'] ?? '')));
        $fileCfg = self::getDomainConfig(self::slug($server));
        $aliases = self::parseAliasList($fileCfg['aliases'] ?? []);
        // Optional egg env DOMAIN_ALIASES=a.com,b.com
        if (!empty($env['DOMAIN_ALIASES'])) {
            $aliases = array_values(array_unique(array_merge(
                $aliases,
                self::parseAliasList($env['DOMAIN_ALIASES'])
            )));
        }
        $autoWww = array_key_exists('auto_www', $fileCfg)
            ? (bool) $fileCfg['auto_www']
            : true;

        // Primary wins; drop alias that duplicates primary or its www twin when auto.
        $aliases = array_values(array_filter($aliases, static function ($a) use ($primary) {
            if ($a === '' || $a === $primary) {
                return false;
            }
            if ($primary !== '' && ($a === 'www.' . $primary || $primary === 'www.' . $a)) {
                return false;
            }

            return true;
        }));

        if ($primary === '' && !empty($fileCfg['primary'])) {
            $primary = strtolower(trim((string) $fileCfg['primary']));
        }

        return [
            'primary' => $primary,
            'aliases' => $aliases,
            'auto_www' => $autoWww,
        ];
    }

    public static function domainsDir(): string
    {
        $dir = dirname(self::confDir()) . '/domains';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /**
     * @return array<string,mixed>
     */
    public static function getDomainConfig(string $slug): array
    {
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
        $path = self::domainsDir() . '/' . $slug . '.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string,mixed> $cfg
     */
    public static function putDomainConfig(string $slug, array $cfg): void
    {
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
        if ($slug === '') {
            return;
        }
        $path = self::domainsDir() . '/' . $slug . '.json';
        @file_put_contents($path, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * @param list<string> $hosts
     * @return array{host:string,slug:string}|null
     */
    private static function findHostConflict(array $hosts, string $ownSlug): ?array
    {
        foreach (self::listVhosts() as $row) {
            if (($row['slug'] ?? '') === $ownSlug) {
                continue;
            }
            $existing = preg_split('/\s+/', (string) ($row['server_names'] ?? '')) ?: [];
            foreach ($hosts as $h) {
                if (in_array($h, $existing, true)) {
                    return ['host' => $h, 'slug' => (string) $row['slug']];
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $aliases
     */
    private static function renderVhost(
        string $serverNames,
        string $upstream,
        string $uuidShort,
        string $domain,
        array $aliases = []
    ): string {
        $aliasLine = $aliases === [] ? '' : ('# aliases=' . implode(',', $aliases) . "\n");

        return <<<NGINX
# Managed by prmhosting EdgeRouter — do not edit by hand
# server={$uuidShort} domain={$domain} upstream={$upstream}
{$aliasLine}server {
    listen 80;
    server_name {$serverNames};

    location / {
        proxy_http_version 1.1;
        proxy_pass http://{$upstream};
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host \$host;
        proxy_set_header X-Forwarded-Port 80;
        proxy_set_header CF-Connecting-IP \$http_cf_connecting_ip;
        proxy_set_header CF-Ray \$http_cf_ray;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$connection_upgrade;
        # Hide Wings allocation port in upstream redirects (WP Location: :8082 etc.)
        proxy_redirect ~^https?://([^:]+):\\d+(/.*)?\$ \$scheme://\$1\$2;
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        client_max_body_size 128m;
        proxy_buffering off;
    }
}

NGINX;
    }

    private static function removeFile(string $slug): void
    {
        $file = self::confDir() . '/' . $slug . '.conf';
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * @param list<string> $aliases
     */
    private static function touchState(
        Server $server,
        ?string $domain,
        ?int $port,
        string $action,
        array $aliases = []
    ): void {
        $path = self::STATE_FILE;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $state = [];
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded)) {
                $state = $decoded;
            }
        }
        $state[$server->uuidShort] = [
            'uuid' => $server->uuid,
            'domain' => $domain,
            'aliases' => $aliases,
            'port' => $port,
            'action' => $action,
            'at' => time(),
        ];
        @file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
}

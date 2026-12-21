<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Edge;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the web server's own configuration test on generated edge config (MKB-R09): `nginx -t`,
 * `httpd -t` (apachectl), `caddy validate`, and a structure check for Velocity. The generated file
 * is wrapped in a minimal throwaway configuration in a temporary directory; nothing is installed.
 *
 */
final class ConfigCheck
{
    /**
     * @readonly
     */
    private EdgeExporter $exporter;
    public function __construct(?EdgeExporter $exporter = null)
    {
        $exporter ??= new EdgeExporter();
        $this->exporter = $exporter;
    }

    /**
     * @param list<EdgeRoute> $routes
     *
     * @return array{status: string, detail: string}
     */
    public function check(string $server, array $routes, ?string $binary = null): array
    {
        $dir = sys_get_temp_dir() . '/mkb-edge-check-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->mkdir($dir);
        try {
            switch ($server) {
                case 'nginx':
                    return $this->nginx($dir, $routes, $binary);
                case 'apache':
                    return $this->apache($dir, $routes, $binary);
                case 'caddy':
                    return $this->caddy($dir, $routes, $binary);
                case 'velocity':
                    return $this->velocity($routes);
                default:
                    return ['status' => 'FAIL', 'detail' => 'unknown server ' . $server];
            }
        } finally {
            $fs->remove($dir);
        }
    }

    /**
     * @param list<EdgeRoute> $routes
     *
     * @return array{status: string, detail: string}
     */
    private function nginx(string $dir, array $routes, ?string $binary): array
    {
        $binary ??= (new ExecutableFinder())->find('nginx', null, ['/usr/sbin', '/usr/local/sbin']);
        if (null === $binary) {
            return ['status' => 'SKIP', 'detail' => 'nginx not installed'];
        }
        foreach (['/etc/nginx/fastcgi_params', '/usr/local/etc/nginx/fastcgi_params'] as $params) {
            if (is_file($params)) {
                copy($params, $dir . '/fastcgi_params');
                break;
            }
        }
        if (!is_file($dir . '/fastcgi_params')) {
            file_put_contents($dir . '/fastcgi_params', "fastcgi_param QUERY_STRING \$query_string;\n");
        }
        [$locations, $servers] = $this->exporter->nginxParts($routes);
        file_put_contents($dir . '/nginx.conf', sprintf(
            "pid %s/nginx.pid;\nerror_log %s/error.log;\nevents {}\nhttp {\n    access_log off;\n    client_body_temp_path %s;\n    server {\n        listen 127.0.0.1:%d;\n%s\n    }\n%s\n}\n",
            $dir, $dir, $dir, self::freePort(), implode("\n", $locations), implode("\n", $servers),
        ));

        return $this->run([$binary, '-t', '-q', '-p', $dir, '-c', $dir . '/nginx.conf']);
    }

    /**
     * @param list<EdgeRoute> $routes
     *
     * @return array{status: string, detail: string}
     */
    private function apache(string $dir, array $routes, ?string $binary): array
    {
        $binary ??= (new ExecutableFinder())->find('httpd', null, ['/usr/sbin']) ?? (new ExecutableFinder())->find('apache2', null, ['/usr/sbin']);
        if (null === $binary) {
            return ['status' => 'SKIP', 'detail' => 'httpd/apache2 not installed'];
        }
        $modules = is_dir('/etc/httpd/conf.modules.d') ? 'Include /etc/httpd/conf.modules.d/*.conf'
            : (is_dir('/etc/apache2/mods-enabled') ? "IncludeOptional /etc/apache2/mods-enabled/*.load\nIncludeOptional /etc/apache2/mods-enabled/*.conf" : '');
        $serverRoot = is_dir('/etc/httpd') ? '/etc/httpd' : '/etc/apache2';
        file_put_contents($dir . '/edge.conf', $this->exporter->export('apache', $routes));
        // The modules the generated rules need, loaded when the distribution's set does not.
        $load = '';
        $moduleDir = null;
        foreach (['/usr/lib/apache2/modules', '/usr/lib64/httpd/modules', '/etc/httpd/modules', '/usr/libexec/apache2'] as $candidate) {
            if (is_file($candidate . '/mod_rewrite.so')) {
                $moduleDir = $candidate;
                break;
            }
        }
        if (null !== $moduleDir) {
            foreach (['rewrite', 'headers', 'proxy', 'proxy_fcgi', 'proxy_http', 'unique_id'] as $m) {
                if (is_file($moduleDir . '/mod_' . $m . '.so')) {
                    $load .= sprintf("<IfModule !mod_%s.c>\n    LoadModule %s_module %s/mod_%s.so\n</IfModule>\n", $m, $m, $moduleDir, $m);
                }
            }
        }
        file_put_contents($dir . '/httpd.conf', sprintf(
            "ServerRoot %s\n%s\n%sPidFile %s/httpd.pid\nErrorLog %s/error.log\nListen 127.0.0.1:1\nServerName mkb-check.invalid\n<VirtualHost 127.0.0.1:1>\n    Include %s/edge.conf\n</VirtualHost>\n",
            $serverRoot, $modules, $load, $dir, $dir, $dir,
        ));

        return $this->run([$binary, '-t', '-f', $dir . '/httpd.conf']);
    }

    /**
     * @param list<EdgeRoute> $routes
     *
     * @return array{status: string, detail: string}
     */
    private function caddy(string $dir, array $routes, ?string $binary): array
    {
        $binary ??= (new ExecutableFinder())->find('caddy') ?? (new ExecutableFinder())->find('frankenphp');
        if (null === $binary) {
            return ['status' => 'SKIP', 'detail' => 'caddy/frankenphp not installed'];
        }
        file_put_contents($dir . '/edge.caddy', $this->exporter->export('caddy', $routes));
        file_put_contents($dir . '/Caddyfile', sprintf("{\n    admin off\n}\nhttp://127.0.0.1:1 {\n    import %s/edge.caddy\n}\n", $dir));

        return $this->run([$binary, 'validate', '--adapter', 'caddyfile', '--config', $dir . '/Caddyfile']);
    }

    /**
     * @param list<EdgeRoute> $routes
     *
     * @return array{status: string, detail: string}
     */
    private function velocity(array $routes): array
    {
        try {
            $data = json_decode($this->exporter->export('velocity', $routes), true, 512, JSON_THROW_ON_ERROR);
        } catch (EdgeExportException $e) {
            return ['status' => 'FAIL', 'detail' => $e->getMessage()];
        }
        $ok = \is_array($data['Q']['webserver']['upstreams'] ?? null);

        return ['status' => $ok ? 'PASS' : 'FAIL', 'detail' => $ok ? 'valid Velocity conf snippet' : 'no Q.webserver.upstreams'];
    }

    /** nginx -t binds the listen sockets; an unprivileged run needs a free high port. */
    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            return 18080;
        }
        $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);

        return $port;
    }

    /**
     * @param list<string> $command
     *
     * @return array{status: string, detail: string}
     */
    private function run(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(60);
        $process->run();
        $out = trim($process->getErrorOutput() . "\n" . $process->getOutput());

        return ['status' => $process->isSuccessful() ? 'PASS' : 'FAIL', 'detail' => basename($command[0]) . ': ' . ('' === $out ? 'ok' : $out)];
    }
}

<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Extracción segura de metadatos para vistas previas de enlaces.
 *
 * Controles aplicados antes de cada petición y en cada redirección:
 * - Sólo http/https, puertos 80/443 y sin credenciales en la URL.
 * - Resolución DNS (o IP literal) rechazando rangos privados, loopback,
 *   link-local, multicast, reservados y equivalentes IPv6.
 * - Máximo 3 redirecciones revalidadas, timeout de 5 s por petición,
 *   sin cookies, User-Agent identificable y cuerpo limitado por lectura.
 * - Metadatos sólo de HTML; imágenes sólo si el MIME real es JPEG/PNG/WebP.
 *
 * Cualquier fallo devuelve null sin lanzar excepciones al llamador.
 */
final class LinkPreviewFetcher
{
    public const MAX_URL_LENGTH = 2048;
    public const MAX_HTML_BYTES = 524288;
    public const MAX_IMAGE_BYTES = 1048576;
    public const MAX_REDIRECTS = 3;
    public const TIMEOUT_SECONDS = 5;
    public const TITLE_MAX = 200;
    public const DESCRIPTION_MAX = 400;
    public const USER_AGENT = 'NexoChat-LinkPreview/1.0 (internal chat)';

    private const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Rangos IPv4 no públicos que nunca se deben contactar. */
    private const BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /** @var callable(string): array<int, string>|null */
    private $resolver;

    /**
     * @param  callable(string): array<int, string>|null  $resolver
     *         Sustituye la resolución DNS real; los tests lo inyectan.
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    /**
     * Primer enlace http(s) del texto (máximo 2048 caracteres), recortando
     * puntuación final habitual sin romper query strings ni rutas.
     */
    public static function extractFirstUrl(string $text): ?string
    {
        if (!preg_match_all('~https?://[^\s<>"\']+~i', $text, $matches)) {
            return null;
        }

        foreach ($matches[0] as $candidate) {
            $url = rtrim($candidate, ".,;:!?)]}'\"");
            if ($url === '') {
                continue;
            }
            $parts = parse_url($url);
            if (!is_array($parts) || empty($parts['host'])) {
                continue;
            }
            if (strlen($url) > self::MAX_URL_LENGTH) {
                continue;
            }

            return $url;
        }

        return null;
    }

    /**
     * Devuelve los metadatos del enlace y la clave privada de la imagen (si
     * se pudo descargar validada), o null ante cualquier fallo.
     *
     * @return array{url: string, title: ?string, description: ?string, site_name: ?string, image_key: ?string}|null
     */
    public function fetch(string $url): ?array
    {
        try {
            $url = trim($url);
            if ($url === '' || strlen($url) > self::MAX_URL_LENGTH) {
                return null;
            }

            $page = $this->request($url, self::MAX_HTML_BYTES);
            if ($page === null) {
                return null;
            }

            if (!str_starts_with(strtolower($page['content_type']), 'text/html')) {
                return null;
            }

            $meta = $this->parseHtml($page['body']);
            $title = $this->cleanText($meta['title'] ?? null, self::TITLE_MAX);
            $description = $this->cleanText($meta['description'] ?? null, self::DESCRIPTION_MAX);
            $siteName = $this->cleanText($meta['site_name'] ?? null, self::TITLE_MAX);

            $imageKey = null;
            $rawImage = $meta['image'] ?? null;
            if (is_string($rawImage) && trim($rawImage) !== '') {
                $imageUrl = $this->resolveUrl($page['url'], trim($rawImage));
                if ($imageUrl !== null) {
                    $imageKey = $this->downloadImage($imageUrl);
                }
            }

            // Sin ningún metadato ni imagen no se crea una tarjeta vacía.
            if ($title === null && $description === null && $siteName === null && $imageKey === null) {
                return null;
            }

            return [
                'url' => $url,
                'title' => $title,
                'description' => $description,
                'site_name' => $siteName,
                'image_key' => $imageKey,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Descarga y valida una página o imagen siguiendo redirecciones de forma
     * manual para revalidar cada destino.
     *
     * @return array{body: string, url: string, content_type: string}|null
     */
    private function request(string $url, int $maxBytes): ?array
    {
        $current = $url;

        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            $target = $this->validateUrl($current);
            if ($target === null) {
                return null;
            }

            $response = $this->send($target);
            if ($response === null) {
                return null;
            }

            $status = $response->status();
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($redirect === self::MAX_REDIRECTS) {
                    return null;
                }
                $location = $response->header('Location');
                if (!is_string($location) || trim($location) === '') {
                    return null;
                }
                $next = $this->resolveUrl($current, trim($location));
                if ($next === null) {
                    return null;
                }
                $current = $next;
                continue;
            }

            if ($status < 200 || $status >= 300) {
                return null;
            }

            $body = $this->readLimitedBody($response, $maxBytes);
            if ($body === null) {
                return null;
            }

            return [
                'body' => $body,
                'url' => $current,
                'content_type' => strtolower(trim((string) $response->header('Content-Type'))),
            ];
        }

        return null;
    }

    /**
     * Realiza una única petición GET sin redirecciones automáticas, cookies
     * ni credenciales; el host ya fue validado y se fija el IP resuelto en
     * curl cuando es IPv4 para reducir el riesgo de DNS rebinding.
     *
     * @param  array{url: string, scheme: string, host: string, port: ?int, ips: array<int, string>}  $target
     */
    private function send(array $target): ?Response
    {
        $options = [
            'allow_redirects' => false,
            'cookies' => false,
            'http_errors' => false,
            'stream' => true,
        ];

        if (!filter_var($target['host'], FILTER_VALIDATE_IP)) {
            foreach ($target['ips'] as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    if (defined('CURLOPT_RESOLVE')) {
                        $port = $target['port'] ?? ($target['scheme'] === 'https' ? 443 : 80);
                        $options['curl'] = [CURLOPT_RESOLVE => [$target['host'].':'.$port.':'.$ip]];
                    }
                    break;
                }
            }
        }

        try {
            return Http::withOptions($options)
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->get($target['url']);
        } catch (\Throwable) {
            return null;
        }
    }

    private function readLimitedBody(Response $response, int $maxBytes): ?string
    {
        $contentLength = $response->header('Content-Length');
        if (is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
            return null;
        }

        try {
            $stream = $response->toPsrResponse()->getBody();
        } catch (\Throwable) {
            return null;
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = '';
        while (! $stream->eof()) {
            $remaining = $maxBytes + 1 - strlen($body);
            if ($remaining <= 0) {
                return null;
            }
            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
            if (strlen($body) > $maxBytes) {
                return null;
            }
        }

        return strlen($body) > $maxBytes ? null : $body;
    }

    /**
     * Valida esquema, credenciales, puerto y todos los IPs resueltos.
     *
     * @return array{url: string, scheme: string, host: string, port: ?int, ips: array<int, string>}|null
     */
    private function validateUrl(string $url): ?array
    {
        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F\s]/', $url) || str_contains($url, '\\')) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (!isset($parts['host'])) {
            return null;
        }

        $host = strtolower(rtrim(trim((string) $parts['host'], '[]'), '.'));
        if ($host === '' || str_contains($host, '%')) {
            return null;
        }
        if (!filter_var($host, FILTER_VALIDATE_IP)
            && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port !== null && !in_array($port, [80, 443], true)) {
            return null;
        }

        $ips = $this->resolveHost($host);
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                return null;
            }
        }

        return [
            'url' => $url,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'ips' => $ips,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        if ($this->resolver !== null) {
            try {
                $result = ($this->resolver)($host);
            } catch (\Throwable) {
                return [];
            }
            if (!is_array($result)) {
                return [];
            }
            $ips = [];
            foreach ($result as $ip) {
                if (is_string($ip) && trim($ip) !== '') {
                    $ips[] = trim($ip);
                }
            }

            return array_values(array_unique($ips));
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
        }
        if (defined('DNS_AAAA')) {
            $v6 = @dns_get_record($host, DNS_AAAA);
            if (is_array($v6)) {
                foreach ($v6 as $record) {
                    if (is_array($record) && isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
                if ($this->ipv4InCidr($ip, $cidr)) {
                    return false;
                }
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        // IPv4 mapeada (::ffff:0:0/96): se valida el IPv4 embebido.
        if (substr($packed, 0, 10) === str_repeat("\0", 10)
            && ord($packed[10]) === 0xff && ord($packed[11]) === 0xff) {
            $embedded = inet_ntop(substr($packed, 12, 4));

            return is_string($embedded) && $this->isPublicIp($embedded);
        }

        // ::/96 (incluye :: y ::1) no son destinos públicos.
        if (substr($packed, 0, 12) === str_repeat("\0", 12)) {
            return false;
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);

        // fc00::/7 (unique local), fe80::/10 (link-local) y ff00::/8 (multicast).
        if (($first & 0xfe) === 0xfc) {
            return false;
        }
        if ($first === 0xfe && ($second & 0xc0) === 0x80) {
            return false;
        }
        if ($first === 0xff) {
            return false;
        }
        // 2001:db8::/32 (documentación).
        if (substr($packed, 0, 4) === "\x20\x01\x0d\xb8") {
            return false;
        }

        // Sólo se acepta unicast global 2000::/3 además de lo anterior.
        return ($first & 0xe0) === 0x20;
    }

    private function ipv4InCidr(string $ip, string $cidr): bool
    {
        [$network, $prefix] = explode('/', $cidr, 2);
        $ipLong = ip2long($ip);
        $networkLong = ip2long($network);
        if ($ipLong === false || $networkLong === false) {
            return false;
        }
        $prefix = (int) $prefix;
        $mask = $prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;

        return (($ipLong & 0xFFFFFFFF) & $mask) === (($networkLong & 0xFFFFFFFF) & $mask);
    }

    /**
     * @return array{title: ?string, description: ?string, site_name: ?string, image: ?string}
     */
    private function parseHtml(string $html): array
    {
        if (class_exists(\DOMDocument::class)) {
            $previous = libxml_use_internal_errors(true);
            $dom = new \DOMDocument();
            $loaded = $dom->loadHTML(
                '<?xml encoding="UTF-8">'.$html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
            );
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            if ($loaded) {
                $xpath = new \DOMXPath($dom);
                $map = [];
                $nodes = $xpath->query('//meta');
                if ($nodes !== false) {
                    foreach ($nodes as $node) {
                        if (!$node instanceof \DOMElement) {
                            continue;
                        }
                        $property = strtolower(trim($node->getAttribute('property')));
                        if ($property === '') {
                            $property = strtolower(trim($node->getAttribute('name')));
                        }
                        $content = $node->getAttribute('content');
                        if ($property !== '' && trim($content) !== '' && !isset($map[$property])) {
                            $map[$property] = $content;
                        }
                    }
                }

                $title = $map['og:title'] ?? null;
                if ($title === null || trim($title) === '') {
                    $titles = $xpath->query('//title');
                    if ($titles !== false && $titles->length > 0) {
                        $title = $titles->item(0)?->textContent;
                    }
                }

                return [
                    'title' => $title,
                    'description' => $map['og:description'] ?? $map['description'] ?? null,
                    'site_name' => $map['og:site_name'] ?? null,
                    'image' => $map['og:image'] ?? null,
                ];
            }
        }

        return $this->parseHtmlFallback($html);
    }

    /**
     * Respaldo sin DOMDocument para entornos mínimos.
     *
     * @return array{title: ?string, description: ?string, site_name: ?string, image: ?string}
     */
    private function parseHtmlFallback(string $html): array
    {
        $map = [];
        if (preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                $property = '';
                if (preg_match('/(?:property|name)\s*=\s*(["\'])(.*?)\1/i', $tag, $match)) {
                    $property = strtolower(trim($match[2]));
                }
                $content = null;
                if (preg_match('/content\s*=\s*(["\'])(.*?)\1/is', $tag, $match)) {
                    $content = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                if ($property !== '' && $content !== null && trim($content) !== '' && !isset($map[$property])) {
                    $map[$property] = $content;
                }
            }
        }

        $title = $map['og:title'] ?? null;
        if (($title === null || trim($title) === '')
            && preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $match)) {
            $title = html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return [
            'title' => $title,
            'description' => $map['og:description'] ?? $map['description'] ?? null,
            'site_name' => $map['og:site_name'] ?? null,
            'image' => $map['og:image'] ?? null,
        ];
    }

    private function cleanText(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $max, 'UTF-8');
    }

    private function downloadImage(string $url): ?string
    {
        $result = $this->request($url, self::MAX_IMAGE_BYTES);
        if ($result === null) {
            return null;
        }

        $body = $result['body'];
        if ($body === '') {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        if (!is_string($mime) || !isset(self::ALLOWED_IMAGE_MIMES[$mime])) {
            return null;
        }
        if (@getimagesizefromstring($body) === false) {
            return null;
        }

        $key = 'link-previews/'.(string) Str::uuid().'.'.self::ALLOWED_IMAGE_MIMES[$mime];
        try {
            if (!Storage::disk('local')->put($key, $body)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $key;
    }

    private function resolveUrl(string $base, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*:~', $location)) {
            return $location;
        }

        $baseParts = parse_url($base);
        if (!is_array($baseParts) || empty($baseParts['scheme']) || empty($baseParts['host'])) {
            return null;
        }

        $scheme = $baseParts['scheme'];
        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        $authority = $scheme.'://'.$baseParts['host']
            .(isset($baseParts['port']) ? ':'.$baseParts['port'] : '');
        $path = $baseParts['path'] ?? '/';

        if (str_starts_with($location, '/')) {
            return $authority.$location;
        }
        if (str_starts_with($location, '?')) {
            return $authority.$path.$location;
        }

        $slash = strrpos($path, '/');
        $directory = $slash === false ? '/' : substr($path, 0, $slash + 1);

        return $authority.$directory.$location;
    }
}

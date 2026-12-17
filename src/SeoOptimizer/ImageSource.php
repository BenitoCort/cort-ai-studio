<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\Diagnostics;
use WP_Error;

defined('ABSPATH') || exit;

final class ImageSource
{
    private const MAX_BYTES = 2 * MB_IN_BYTES;
    private const MIME = ['image/jpeg', 'image/png', 'image/webp'];

    public function read(int $id, string $detail): array|WP_Error
    {
        if (!$id || !wp_attachment_is_image($id) || !current_user_can('read_post', $id)) {
            return Fields::error('vision_access', __('The image is not a readable Media Library attachment. Enter its alt text manually.', 'cort-ai-studio'));
        }
        $uploads = wp_get_upload_dir();
        $base = realpath($uploads['basedir']);
        $root = $base ? trailingslashit(wp_normalize_path($base)) : '';
        $full = $this->local_path(get_attached_file($id, true), $root);
        $sizes = $detail === 'low' ? ['medium', 'medium_large', 'large', 'full'] : ['large', 'full', 'medium_large', 'medium'];
        $error = null;
        foreach ($sizes as $size) {
            $variant = $size === 'full' ? false : image_get_intermediate_size($id, $size);
            $relative = $variant['path'] ?? '';
            $path = $size === 'full' ? $full : $this->local_path($relative !== '' ? $root . $relative : '', $root);
            if (!$path || ($full && $path !== $full && @filemtime($path) < @filemtime($full))) continue;
            $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if (!is_string($bytes)) continue;
            $image = $this->validate($bytes);
            if (!is_wp_error($image)) {
                // Include the current original when using a derivative. Some media replacement plugins keep the same attachment ID and URL.
                $original = $full && $path !== $full ? $this->original_revision($full) : '';
                $image['fingerprint'] = hash('sha256', $image['bytes'] . $original);
                return $image;
            }
            $error = $image;
        }
        if ($error) return $error;

        // Offloaded media can be read from a public attachment URL. Fetch and validate the bytes here so credentials, URLs and paths stay out of the prompt.
        $url = wp_get_attachment_image_url($id, $detail === 'low' ? 'medium' : 'large');
        $url = $url ?: wp_get_attachment_url($id);
        if (is_string($url) && $this->public_url($url)) {
            $started = microtime(true);
            $http = wp_safe_remote_get($url, ['timeout' => 4, 'redirection' => 0, 'limit_response_size' => self::MAX_BYTES + 1]);
            $status = is_wp_error($http) ? null : ((int) wp_remote_retrieve_response_code($http) ?: null);
            if ($status === 200) {
                $mime = strtolower(trim(explode(';', (string) wp_remote_retrieve_header($http, 'content-type'), 2)[0]));
                $image = $this->validate(wp_remote_retrieve_body($http));
                if (is_wp_error($image)) return $image;
                if ($mime === $image['mime']) {
                    $image['fingerprint'] = hash('sha256', $image['bytes']);
                    return $image;
                }
                return $this->type_error();
            }
            return Diagnostics::make('media_source', [], [
                'http_status' => $status, 'elapsed_ms' => (int) round((microtime(true) - $started) * 1000), 'timeout_seconds' => 4,
                'wordpress_code' => is_wp_error($http) ? Diagnostics::wordpress_identifier($http->get_error_code()) : null,
                'usage_status' => 'not_applicable',
            ], 'cort_ai_seo_vision_file');
        }
        return Fields::error('vision_file', __('The attachment file is missing or unreadable. Check its file permissions or public Media Library URL.', 'cort-ai-studio'));
    }

    private function local_path(mixed $name, string $root): string|false
    {
        $path = $root !== '' && is_string($name) && $name !== '' ? realpath($name) : false;
        return $path && str_starts_with(wp_normalize_path($path), $root) && is_file($path) && is_readable($path) ? $path : false;
    }

    private function original_revision(string $path): string
    {
        $size = @filesize($path);
        if ($size && $size <= 16 * MB_IN_BYTES) return (string) @hash_file('sha256', $path);
        return $size . ':' . @filemtime($path);
    }

    private function public_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment']))
            || (isset($parts['port']) && $parts['port'] !== 443) || !wp_http_validate_url($url)) return false;
        $addresses = gethostbynamel($parts['host']);
        if (!$addresses) return false;
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
        }
        return true;
    }

    private function validate(string $bytes): array|WP_Error
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return Fields::error('vision_size', __('This attachment has no usable image size under 2 MB. Add a smaller image or enter the alt text manually.', 'cort-ai-studio'));
        }
        $info = @getimagesizefromstring($bytes);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, self::MIME, true) || !$info[0] || !$info[1]) return $this->type_error();
        if (max($info[0], $info[1]) > 4096 || $info[0] * $info[1] > 8000000) {
            return Fields::error('vision_dimensions', __('The image is too large to analyze at its available sizes. Add a smaller image or enter the alt text manually.', 'cort-ai-studio'));
        }
        $pixels = match ($mime) {
            'image/jpeg' => $this->jpeg($bytes),
            'image/png' => $this->png($bytes),
            'image/webp' => $this->webp($bytes),
        };
        if ($pixels === '') return $this->type_error();
        return ['bytes' => $pixels, 'mime' => $mime];
    }

    /** Keep the compressed image and color information, leaving out camera data, comments and embedded thumbnails. */
    private function jpeg(string $bytes): string
    {
        $output = substr($bytes, 0, 2);
        $length = strlen($bytes);
        $offset = 2;
        $scan = false;
        while ($offset + 1 < $length) {
            if ($scan) {
                if (!preg_match('/\xff+(?=[^\x00\xd0-\xd7\xff])/s', $bytes, $match, PREG_OFFSET_CAPTURE, $offset)) return '';
                $output .= substr($bytes, $offset, $match[0][1] - $offset);
                $offset = $match[0][1];
            }
            if ($bytes[$offset] !== "\xff") return '';
            $code = $offset + strspn($bytes, "\xff", $offset);
            if ($code >= $length) return '';
            $marker = ord($bytes[$code]);
            if ($marker === 0xd9) return $scan ? $output . "\xff\xd9" : '';
            if ($code + 2 >= $length) return '';
            $size = (ord($bytes[$code + 1]) << 8) + ord($bytes[$code + 2]);
            $end = $code + 1 + $size;
            if ($size < 2 || $end > $length) return '';
            $app = $marker >= 0xe0 && $marker <= 0xef;
            if ((!$app && $marker !== 0xfe) || ($marker === 0xe2 && substr($bytes, $code + 3, 12) === "ICC_PROFILE\0")
                || ($marker === 0xee && $size === 14 && substr($bytes, $code + 3, 5) === 'Adobe')) {
                $output .= substr($bytes, $offset, $end - $offset);
            }
            $scan = $marker === 0xda;
            $offset = $end;
        }
        return '';
    }

    private function png(string $bytes): string
    {
        $output = substr($bytes, 0, 8);
        $length = strlen($bytes);
        $has_pixels = false;
        for ($offset = 8; $offset + 12 <= $length; $offset += $size + 12) {
            $size = unpack('N', $bytes, $offset)[1];
            if ($size > $length - $offset - 12) return '';
            $type = substr($bytes, $offset + 4, 4);
            $has_pixels = $has_pixels || $type === 'IDAT';
            if (in_array($type, ['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB'], true)) {
                $output .= substr($bytes, $offset, $size + 12);
            }
            if ($type === 'IEND') return $has_pixels && $size === 0 ? $output : '';
        }
        return '';
    }

    private function webp(string $bytes): string
    {
        $output = 'WEBP';
        $length = strlen($bytes);
        $has_pixels = false;
        $end = 12;
        for ($offset = 12; $offset + 8 <= $length; $offset = $end) {
            $type = substr($bytes, $offset, 4);
            $size = unpack('V', $bytes, $offset + 4)[1];
            $end = $offset + 8 + $size + ($size % 2);
            if ($end > $length || $type === 'ANIM' || $type === 'ANMF') return '';
            $has_pixels = $has_pixels || $type === 'VP8 ' || $type === 'VP8L';
            if (!in_array($type, ['VP8X', 'VP8 ', 'VP8L', 'ALPH', 'ICCP'], true)) continue;
            $chunk = substr($bytes, $offset, $end - $offset);
            if ($type === 'VP8X') {
                if ($size !== 10 || (ord($chunk[8]) & 0x02)) return '';
                $chunk[8] = chr(ord($chunk[8]) & ~0x0c);
            }
            $output .= $chunk;
        }
        return $has_pixels && $end === $length ? 'RIFF' . pack('V', strlen($output)) . $output : '';
    }

    private function type_error(): WP_Error
    {
        return Fields::error('vision_format', __('The image is damaged or uses an unsupported format. Use a still JPEG, PNG or WebP, or enter the alt text manually.', 'cort-ai-studio'));
    }
}

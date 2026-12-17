<?php
namespace CortAIStudio;

use WP_Error;

defined('ABSPATH') || exit;

final class Images
{
    private const HOLD_BYTES = 4 * MB_IN_BYTES;

    public function prompt(array $plan, string $style, string $size, bool $page = false): string
    {
        $subject = $page ? 'Create an editorial photograph for the specified website section. ' : 'Create a professional editorial blog image. ';
        return $subject . 'Render an original, realistic visual with a clean composition in ' .
            $size . ' format. No text, watermarks or invented logos. Do not depict the scene as proof of real company work. ' .
            $plan['prompt'] . ($style === '' ? '' : "\nPreferred visual direction: " . $style);
    }

    public function existing(int $post, string $request, string $slot): int
    {
        $ids = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_parent' => $post,
            'name' => $this->slug($request, $slot),
            'posts_per_page' => 1,
            'fields' => 'ids',
        ]);
        return (int) ($ids[0] ?? 0);
    }

    public function save(int $post, string $request, string $slot, array $plan, mixed $encoded): int|WP_Error
    {
        if (!current_user_can('upload_files') || !current_user_can('edit_post', $post) || get_post_status($post) !== 'draft') {
            return new WP_Error('cort_ai_upload_permission', __('WordPress permissions or draft status prevent saving the image.', 'cort-ai-studio'));
        }
        $existing = $this->existing($post, $request, $slot);
        if ($existing) {
            $this->ensure_alt($existing, $plan['alt']);
            return $existing;
        }

        $bytes = $this->jpeg($encoded);
        if ($bytes === null) {
            return new WP_Error('cort_ai_image_invalid', __('OpenAI did not return a valid JPEG within the supported file size.', 'cort-ai-studio'));
        }
        unset($encoded);

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $slug = $this->slug($request, $slot);
        $name = $slug . '.jpg';
        $date = substr((string) get_post_field('post_date', $post, 'raw'), 0, 7);
        $uploads = wp_upload_dir($date);
        if (!empty($uploads['error'])) return $this->error(__('WordPress could not prepare the uploads directory.', 'cort-ai-studio'));
        $path = trailingslashit($uploads['path']) . $name;
        if (is_file($path)) {
            // An interruption can occur between writing the upload and inserting its attachment row.
            if (filesize($path) !== strlen($bytes) || hash_file('sha256', $path) !== hash('sha256', $bytes)) {
                return $this->error(__('An existing file prevented recovery of the generated image.', 'cort-ai-studio'));
            }
            return $this->attach($post, $plan, $slug, $path, trailingslashit($uploads['url']) . $name);
        }
        $temp = wp_tempnam($name);
        if (!$temp) {
            return $this->error(__('WordPress could not create a temporary image file.', 'cort-ai-studio'));
        }
        try {
            if (@file_put_contents($temp, $bytes) !== strlen($bytes)) {
                return $this->error(__('WordPress could not write the generated image to disk.', 'cort-ai-studio'));
            }
            $file_size = strlen($bytes);
            unset($bytes);
            $upload = ['name' => $name, 'tmp_name' => $temp, 'error' => 0, 'size' => $file_size];
            $file = wp_handle_sideload($upload, ['test_form' => false], $date);
            if (!empty($file['error'])) return $this->error(__('WordPress could not move the image to its uploads directory.', 'cort-ai-studio'));
            return $this->attach($post, $plan, $slug, $file['file'], $file['url']);
        } finally {
            if (is_file($temp)) {
                wp_delete_file($temp);
            }
        }
    }

    private function attach(int $post, array $plan, string $slug, string $path, string $url): int|WP_Error
    {
        $attachment = wp_insert_attachment(wp_slash([
            'post_mime_type' => 'image/jpeg', 'guid' => $url, 'post_title' => $plan['title'], 'post_name' => $slug,
        ]), $path, $post, true);
        if (is_wp_error($attachment) || !$attachment) {
            wp_delete_file($path);
            return $this->error(__('WordPress could not save the image in the Media Library. Check the uploads directory and image settings.', 'cort-ai-studio'));
        }
        $this->ensure_alt((int) $attachment, $plan['alt']);
        wp_update_attachment_metadata($attachment, wp_generate_attachment_metadata($attachment, $path));
        return (int) $attachment;
    }

    public function hold(string $request, string $slot, mixed $encoded): bool
    {
        return is_string($encoded) && strlen($encoded) <= self::HOLD_BYTES && $this->jpeg($encoded) !== null
            && set_transient($this->hold_key($request, $slot), $encoded, 2 * HOUR_IN_SECONDS);
    }

    public function held(string $request, string $slot): ?string
    {
        $value = get_transient($this->hold_key($request, $slot));
        return is_string($value) ? $value : null;
    }

    public function release(string $request, string $slot): void
    {
        delete_transient($this->hold_key($request, $slot));
    }

    private function hold_key(string $request, string $slot): string
    {
        return 'cort_ai_image_' . hash('sha256', $request . ':' . $slot);
    }

    private function jpeg(mixed $encoded): ?string
    {
        $bytes = is_string($encoded) && strlen($encoded) <= 16 * MB_IN_BYTES ? base64_decode($encoded, true) : false;
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        return $info && $info['mime'] === 'image/jpeg' && max($info[0], $info[1]) <= 4096 && strlen($bytes) <= 12 * MB_IN_BYTES ? $bytes : null;
    }

    public function ensure_alt(int $id, string $alt): void
    {
        add_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt), true);
    }

    private function slug(string $request, string $slot): string
    {
        return 'cort-ai-' . $request . '-' . str_replace('_', '-', $slot);
    }

    private function error(string $message): WP_Error
    {
        return new WP_Error('cort_ai_image_media', $message);
    }
}

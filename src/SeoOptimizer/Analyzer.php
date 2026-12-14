<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\PageBuilder\ElementorAdapter;
use CortAIStudio\PageBuilder\Support;
use CortAIStudio\Text;
use WP_Error;
use WP_HTML_Tag_Processor;
use WP_Post;

defined('ABSPATH') || exit;

final class Analyzer
{
    public const IMAGE_LIMIT = 300;
    private const HEADING_LIMIT = 60;
    private const BODY_LIMIT = 8000;

    public function post(int $id): WP_Post|WP_Error
    {
        $post = get_post($id);
        if (!$post || !in_array($post->post_type, ['post', 'page'], true) || !in_array($post->post_status, Fields::STATUSES, true)
            || !current_user_can('edit_post', $id) || get_post_meta($id, '_cort_ai_pb_preview', true)) {
            return Fields::error('post', __('Select a page or post you are allowed to edit.', 'cort-ai-studio'), 403);
        }
        return $post;
    }

    public function read(int $id): array|WP_Error
    {
        $post = $this->post($id);
        if (is_wp_error($post)) return $post;
        if (strlen($post->post_content) > 2 * MB_IN_BYTES) {
            return Fields::error('size', __('This document exceeds the SEO analysis size limit.', 'cort-ai-studio'), 413);
        }

        $seo = Fields::read($id);
        $saved = Placements::read($id);
        $raw = get_post_meta($id, '_elementor_data', true);
        $mode = get_post_meta($id, '_elementor_edit_mode', true);
        $featured = (int) get_post_thumbnail_id($id);
        $state = [
            'body' => '', 'headings' => [], 'images' => [], 'heading' => '', 'featured' => $featured,
            'nearby' => '', 'saved' => $saved, 'limited' => false, 'unmapped' => false,
        ];
        $editor = has_blocks($post->post_content) ? 'gutenberg' : 'classic';
        $notices = [];
        if ($featured) {
            $this->image($state, ['id' => $featured, 'alt' => null], 'featured', __('Featured image', 'cort-ai-studio'));
        }
        if ($mode === 'builder' && $raw !== '' && $raw !== '[]') {
            if (!class_exists('Elementor\\Plugin') || empty(\Elementor\Plugin::$instance->documents)) {
                return Fields::error('elementor', __('Activate Elementor to analyze the saved builder document.', 'cort-ai-studio'), 409);
            }
            $elements = (new ElementorAdapter())->read_elements($id);
            if (is_wp_error($elements)) return $elements;
            $editor = 'elementor';
            $this->elements($elements, $state, 'elementor');
        } else {
            $this->blocks(parse_blocks($post->post_content), $state, 'content');
        }

        // Identical source blocks (or repeated widget IDs) cannot be safely addressed by placement.
        $occurrences = array_count_values(array_filter(array_column($state['images'], 'placement')));
        foreach ($state['images'] as &$image) {
            if ($image['placement'] !== '' && $occurrences[$image['placement']] === 1 && !$state['limited']) {
                array_unshift($image['scopes'], 'placement');
            }
        }
        unset($image);
        if ($state['unmapped']) $notices[] = __('Dynamic content and Elementor widgets outside the supported content fields may be omitted.', 'cort-ai-studio');
        if ($state['limited']) $notices[] = __('The document reached the image or nesting limit. Placement changes are unavailable for this analysis.', 'cort-ai-studio');
        $body = trim($state['body']);
        $excerpt = self::semantic($post->post_excerpt, 500);
        $edit_url = get_edit_post_link($id, 'raw');
        $elementor_url = $editor === 'elementor' ? add_query_arg(['post' => $id, 'action' => 'elementor'], admin_url('post.php')) : '';
        return [
            'id' => $id, 'title' => self::semantic($post->post_title, 200), 'slug' => $post->post_name, 'url' => get_permalink($id) ?: '',
            'excerpt' => $excerpt ?: Text::cut($body, 360), 'type' => $post->post_type, 'status' => $post->post_status, 'editor' => $editor,
            'headings' => $state['headings'], 'body' => $body, 'seo' => $seo, 'images' => $state['images'], 'notices' => $notices,
            'edit_url' => $edit_url ?: '', 'elementor_url' => $elementor_url, 'preview_url' => is_post_status_viewable($post->post_status)
                ? (get_permalink($id) ?: '') : (get_preview_post_link($post) ?: ''),
            'revision' => Support::hash([
                $post->post_title, $post->post_name, $post->post_content, $post->post_excerpt, $post->post_status,
                $post->post_password, $post->post_parent, $post->post_author, $post->post_modified_gmt,
                $raw, $mode, $featured, $seo['provider'], $seo['both_active'], $seo['raw'], $saved,
            ]),
        ];
    }

    private function blocks(array $blocks, array &$state, string $parent, int $depth = 0): void
    {
        if ($depth > 24) {
            $state['limited'] = true;
            return;
        }
        foreach ($blocks as $i => $block) {
            $name = $block['blockName'] ?? null;
            $attrs = $block['attrs'] ?? [];
            $path = $parent . '.' . $i;
            $location = $name ? (explode('/', $name, 2)[1] ?? $name) : __('Classic content', 'cort-ai-studio');
            $key = Placements::block_key($block);
            $index = 0;
            $child = 0;
            $background = $name === 'core/cover';
            if ($background && !empty($attrs['useFeaturedImage'])) {
                $this->image($state, ['id' => $state['featured'], 'alt' => ''], $path . '.cover', __('Cover background', 'cort-ai-studio'), '', true);
            }
            if (in_array($name, ['core/block', 'core/query', 'core/post-template', 'core/template-part', 'core/shortcode'], true)) $state['unmapped'] = true;
            foreach ($block['innerContent'] ?? [] as $fragment) {
                if (is_string($fragment)) {
                    $this->html($fragment, $state, $path, $location, $key, $index, $name === 'core/image' || $background ? $attrs : [], $background && !empty($attrs['useFeaturedImage']));
                } elseif (isset($block['innerBlocks'][$child])) {
                    $this->blocks([$child => $block['innerBlocks'][$child]], $state, $path, $depth + 1);
                    ++$child;
                }
            }
            if ($background && $index === 0 && empty($attrs['useFeaturedImage']) && !empty($attrs['url'])) {
                $this->image($state, ['id' => $attrs['id'] ?? 0, 'url' => $attrs['url']], $path . '.cover', __('Cover background', 'cort-ai-studio'), '', true);
            }
        }
    }

    private function elements(array $elements, array &$state, string $parent, int $depth = 0, string $section = ''): void
    {
        if ($depth > 24) {
            $state['limited'] = true;
            return;
        }
        foreach ($elements as $i => $element) {
            if (!is_array($element)) continue;
            $path = $parent . '.' . $i;
            $type = $element['elType'] ?? '';
            $widget = is_string($element['widgetType'] ?? null) ? $element['widgetType'] : '';
            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            if ($depth === 0 && in_array($type, ['section', 'container'], true)) {
                $state['heading'] = '';
                $state['nearby'] = '';
            }
            $location = $widget ? 'Elementor / ' . $widget : 'Elementor / ' . $type;
            $label = self::semantic($settings['_title'] ?? '', 100) ?: $section;
            if ($label !== '') $location .= ' / ' . $label;

            foreach (['background_image', 'background_overlay_image', '_background_image', '_background_overlay_image'] as $field) {
                foreach (['', '_tablet', '_mobile'] as $suffix) {
                    $background = $settings[$field . $suffix] ?? null;
                    if (is_array($background)) $this->image($state, $background, $path . '.' . $field . $suffix, $location . ' / ' . __('Background', 'cort-ai-studio'), '', true);
                }
            }
            $slides = is_array($settings['background_slideshow_gallery'] ?? null) ? $settings['background_slideshow_gallery'] : [];
            foreach ($slides as $index => $background) {
                if (is_array($background)) $this->image($state, $background, $path . '.background_slide.' . $index, $location . ' / ' . __('Background', 'cort-ai-studio'), '', true);
            }
            if ($type !== 'widget' && !in_array($type, ['section', 'column', 'container'], true)) {
                $state['unmapped'] = true;
                continue;
            }
            if ($widget) $this->widget($widget, $element, $settings, $state, $path, $location);
            if (is_array($element['elements'] ?? null) && $element['elements']) $this->elements($element['elements'], $state, $path, $depth + 1, $label);
        }
    }

    private function widget(string $widget, array $element, array $settings, array &$state, string $path, string $location): void
    {
        if (!empty($settings['__dynamic__'])) $state['unmapped'] = true;
        $fields = match ($widget) {
            'heading' => ['title'],
            'text-editor' => ['editor'],
            'image' => ['caption'],
            'image-box', 'icon-box' => ['title_text', 'description_text'],
            'button' => ['text'],
            'call-to-action' => ['title', 'description', 'button'],
            'flip-box' => ['title_text_a', 'description_text_a', 'title_text_b', 'description_text_b', 'button_text'],
            'animated-headline' => ['before_text', 'highlighted_text', 'rotating_text', 'after_text'],
            'form' => ['button_text'],
            'testimonial' => ['testimonial_content', 'testimonial_name', 'testimonial_job'],
            'alert' => ['alert_title', 'alert_description'],
            'counter', 'progress' => ['title', 'inner_text', 'ending_number', 'suffix'],
            'icon', 'divider', 'spacer', 'menu-anchor', 'social-icons' => [],
            'html' => ['html'],
            'image-carousel', 'image-gallery', 'gallery', 'accordion', 'toggle', 'tabs', 'nested-tabs', 'nested-accordion', 'icon-list', 'slides' => [],
            default => null,
        };
        if ($fields === null) $state['unmapped'] = true;
        if ($widget === 'animated-headline' && in_array($settings['tag'] ?? 'h2', ['h1', 'h2', 'h3', 'h4'], true)) {
            $headline = [];
            foreach ($fields as $field) {
                if (empty($settings['__dynamic__'][$field])) $headline[] = self::semantic($settings[$field] ?? '', 120);
            }
            $this->heading($state, (int) substr($settings['tag'] ?? 'h2', 1), implode(' ', array_filter($headline)));
            $fields = [];
        }
        foreach ($fields ?? [] as $field) {
            if (!empty($settings['__dynamic__'][$field]) || !is_string($settings[$field] ?? null)) continue;
            $tag = $widget === 'heading' ? ($settings['header_size'] ?? 'h2') : ($field === 'title_text' ? ($settings['title_size'] ?? 'h3') : '');
            if (in_array($tag, ['h1', 'h2', 'h3', 'h4'], true)) {
                $this->heading($state, (int) substr($tag, 1), $settings[$field]);
                continue;
            }
            $index = 0;
            $this->html($settings[$field], $state, $path . '.' . $field, $location, '', $index);
        }

        foreach (['image', 'testimonial_image', 'bg_image'] as $field) {
            if (!is_array($settings[$field] ?? null) || !empty($settings['__dynamic__'][$field])) continue;
            $image = $settings[$field];
            $placement = $field === 'image' && in_array($widget, ['image', 'image-box'], true)
                ? Placements::widget_key(is_string($element['id'] ?? null) ? $element['id'] : '', $image) : '';
            $image['alt'] = !empty($image['id']) ? null : ($image['alt'] ?? '');
            if ($widget === 'image' && $field === 'image' && ($settings['caption_source'] ?? '') === 'custom') $image['caption'] = $settings['caption'] ?? '';
            if ($field === 'image' && in_array($widget, ['image', 'image-box'], true) && empty($settings['__dynamic__']['link'])) {
                $link = is_array($settings['link'] ?? null) ? ($settings['link']['url'] ?? '') : '';
                $image['purpose'] = match ($settings['link_to'] ?? ($widget === 'image-box' ? 'custom' : 'none')) {
                    'file' => 'opens image',
                    'custom' => is_string($link) ? $this->link_purpose($link) : '',
                    default => '',
                };
            }
            $this->image($state, $image, $path . '.' . $field, $location, $placement, $field === 'bg_image');
        }
        foreach (['carousel', 'wp_gallery', 'gallery', 'galleries', 'tabs', 'items', 'icon_list', 'slides'] as $group) {
            if (!is_array($settings[$group] ?? null)) continue;
            foreach ($settings[$group] as $i => $item) {
                if (!is_array($item)) continue;
                foreach (['tab_title', 'tab_content', 'item_title', 'title', 'heading', 'description', 'text'] as $field) {
                    if (!is_string($item[$field] ?? null)) continue;
                    $tag = $settings['slides_title_tag'] ?? 'div';
                    if ($group === 'slides' && $field === 'heading' && in_array($tag, ['h1', 'h2', 'h3', 'h4'], true)) {
                        $this->heading($state, (int) substr($tag, 1), $item[$field]);
                        continue;
                    }
                    $index = 0;
                    $this->html($item[$field], $state, $path . '.' . $group . '.' . $i . '.' . $field, $location, '', $index);
                }
                if (in_array($group, ['carousel', 'wp_gallery', 'gallery'], true)) {
                    $this->image($state, $item, $path . '.' . $group . '.' . $i, $location);
                }
                if ($group === 'galleries' && is_array($item['multiple_gallery'] ?? null)) {
                    foreach ($item['multiple_gallery'] as $j => $image) {
                        if (is_array($image)) $this->image($state, $image, $path . '.galleries.' . $i . '.' . $j, $location);
                    }
                }
                if ($group === 'slides' && is_array($item['background_image'] ?? null)) {
                    $this->image($state, $item['background_image'], $path . '.slides.' . $i, $location, '', true);
                }
            }
        }
    }

    private function html(string $html, array &$state, string $path, string $location, string $key, int &$index, array $attrs = [], bool $skip_cover = false): void
    {
        $html = preg_replace('~<!--.*?-->|<(script|style|template|noscript)\b[^>]*>.*?</\1\s*>~is', ' ', $html) ?? '';
        $tag = '<img\b(?:[^"\'>]|"[^"]*"|\'[^\']*\')*>';
        $caption = substr_count(strtolower($html), '<img') === 1 && preg_match('~<figcaption\b[^>]*>(.*?)</figcaption\s*>~is', $html, $match)
            ? self::semantic($match[1], 200) : '';
        $anchor = '<a\b(?:[^"\'>]|"[^"]*"|\'[^\']*\')*>';
        $segments = preg_split('~(<h[1-4]\b[^>]*>.*?</h[1-4]\s*>|' . $tag . '|' . $anchor . '|</a\s*>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $purpose = '';
        $label = '';
        foreach ($segments as $segment) {
            if (preg_match('~^<h([1-4])\b[^>]*>(.*)</h[1-4]\s*>$~is', $segment, $heading)) {
                $this->heading($state, (int) $heading[1], $heading[2]);
                if (stripos($heading[2], '<img') === false) continue;
                preg_match_all('~' . $tag . '~is', $heading[2], $matches);
                foreach ($matches[0] as $image) $this->html($image, $state, $path, $location, $key, $index, $attrs, $skip_cover);
            } elseif (preg_match('~^<a\b~i', $segment)) {
                $link = new WP_HTML_Tag_Processor($segment);
                if (!$link->next_tag('A')) continue;
                $purpose = $this->link_purpose((string) $link->get_attribute('href'));
                $label = self::semantic($link->get_attribute('aria-label'), 100);
            } elseif (strncasecmp($segment, '</a', 3) === 0) {
                $purpose = $label = '';
            } elseif (strncasecmp($segment, '<img', 4) === 0) {
                $processor = new WP_HTML_Tag_Processor($segment);
                if (!$processor->next_tag('IMG')) continue;
                $classes = (string) $processor->get_attribute('class');
                $cover = str_contains($classes, 'wp-block-cover__image-background');
                if ($cover && $skip_cover) continue;
                $alt = $processor->get_attribute('alt');
                preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/D', $classes, $matches);
                $this->image($state, [
                    'id' => (int) ($matches[1] ?? $attrs['id'] ?? 0), 'url' => $processor->get_attribute('src'),
                    'alt' => is_string($alt) ? $alt : '', 'caption' => $caption,
                    'purpose' => $purpose, 'link_label' => $label,
                ], $path . '.img.' . $index, $location, $key === '' ? '' : $key . '_' . $index, $cover,
                    $processor->get_attribute('aria-hidden') === 'true' || in_array($processor->get_attribute('role'), ['presentation', 'none'], true));
                ++$index;
            } else {
                $this->body($state, $segment);
            }
        }
    }

    private function link_purpose(string $href): string
    {
        if ($href === '') return '';
        if ($href === '/' || untrailingslashit($href) === untrailingslashit(home_url('/'))) return 'home link';
        if (str_starts_with(strtolower($href), 'tel:')) return 'phone link';
        if (str_starts_with(strtolower($href), 'mailto:')) return 'email link';
        return 'linked image';
    }

    private function heading(array &$state, int $level, string $value): void
    {
        $text = self::semantic($value, 200);
        if ($text === '') return;
        $state['heading'] = $text;
        $state['nearby'] = '';
        if (count($state['headings']) < self::HEADING_LIMIT) $state['headings'][] = ['level' => $level, 'text' => $text];
    }

    private function body(array &$state, string $value): void
    {
        $text = self::semantic($value, 1800);
        if ($text === '') return;
        $state['nearby'] = Text::cut($text, 320);
        if (strlen($state['body']) < self::BODY_LIMIT) $state['body'] = Text::cut($state['body'] . "\n" . $text, self::BODY_LIMIT);
    }

    private function image(array &$state, array $source, string $path, string $location, string $key = '', bool $background = false, bool $decorative = false): void
    {
        $url = is_string($source['url'] ?? null) ? esc_url_raw($source['url'], ['http', 'https']) : '';
        $id = is_scalar($source['id'] ?? null) ? absint($source['id']) : 0;
        if ($url && !$id) $id = attachment_url_to_postid(\WP_Http::make_absolute_url($url, home_url('/')));
        if ($id && (!wp_attachment_is_image($id) || !current_user_can('read_post', $id))) $id = 0;
        if ($url === '' && $id) $url = wp_get_attachment_url($id) ?: '';
        if ($url === '') return;
        if (count($state['images']) >= self::IMAGE_LIMIT) {
            $state['limited'] = true;
            return;
        }
        $attachment_alt = $id ? get_post_meta($id, '_wp_attachment_image_alt', false) : [];
        $file = $id ? (string) get_post_meta($id, '_wp_attached_file', true) : '';
        $attachment = $id ? get_post($id) : null;
        $filename = Text::plain(rawurldecode(wp_basename($file ?: (string) wp_parse_url($url, PHP_URL_PATH))), 140);
        $override = $key !== '' && is_array($state['saved'][$key] ?? null) ? $state['saved'][$key] : [];
        $decorative = $background || $decorative || ($override['decorative'] ?? false) === true;
        $alt = $override['alt'] ?? $source['alt'] ?? $attachment_alt[0] ?? '';
        $alt = self::semantic($alt, 500);
        $scopes = !$background && $id && current_user_can('edit_post', $id) ? ['attachment'] : [];
        $state['images'][] = [
            'id' => substr(Support::hash([$path, $key, $id, $url]), 0, 24), 'placement' => $background ? '' : $key,
            'attachment_id' => $id, 'url' => $url, 'thumbnail' => ($id ? wp_get_attachment_image_url($id, 'thumbnail') : '') ?: $url,
            'filename' => $filename, 'location' => $location, 'heading' => $state['heading'], 'nearby' => $state['nearby'],
            'alt' => $alt, 'attachment_alt' => self::semantic($attachment_alt[0] ?? '', 500), 'override' => (bool) $override,
            'attachment_title' => self::semantic($attachment->post_title ?? '', 140),
            'caption' => self::semantic($source['caption'] ?? '', 200) ?: self::semantic($attachment->post_excerpt ?? '', 240),
            'attachment_description' => self::semantic($attachment->post_content ?? '', 260),
            'purpose' => $source['purpose'] ?? '', 'link_label' => $source['link_label'] ?? '',
            'background' => $background, 'decorative' => $decorative, 'missing' => !$decorative && self::missing($alt, $filename), 'scopes' => $scopes,
            'alt_from_attachment' => !isset($source['alt']) && !$override,
            'version' => Support::hash([$attachment_alt, $file, $id ? get_post_meta($id, '_wp_attachment_metadata', true) : '', $url, $source['alt'] ?? null, $override,
                $attachment->post_title ?? '', $attachment->post_excerpt ?? '', $attachment->post_content ?? '', $attachment->post_modified_gmt ?? '']),
        ];
    }

    public static function missing(string $alt, string $filename): bool
    {
        $alt = trim($alt);
        if ($alt === '' || preg_match('~^(?:image|photo|picture|img|dsc|untitled|imagen|foto|sin t[ií]tulo)[ _.-]*(?:\d+[ _.-]*)*(?:\.(?:jpe?g|png|gif|webp|avif|svg))?$~iu', $alt)) return true;
        $normalize = static fn(string $value): string => strtolower(preg_replace('/[^\pL\pN]+/u', '', $value) ?? '');
        return $filename !== '' && ($normalize($alt) === $normalize($filename) || $normalize($alt) === $normalize(pathinfo($filename, PATHINFO_FILENAME)));
    }

    private static function semantic(mixed $value, int $limit): string
    {
        return is_string($value) ? Text::plain(strip_shortcodes($value), $limit) : '';
    }
}

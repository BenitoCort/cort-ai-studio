<?php
use CortAIStudio\Article;

defined('ABSPATH') || exit;

$tone_labels = Article::tones();
$tone_count = count($tone_picker['selected']);
$tone_voice = $tone_picker['selected'] ?: ($tone_picker['inherit'] ? $tone_picker['defaults'] : []);
$tone_summary = implode(' + ', array_intersect_key($tone_labels, array_flip($tone_voice)));
/* translators: %s: the default combination of writing tones. */
$tone_fallback = __('%s (default)', 'cort-ai-studio');
?>
<fieldset class="cort-ai-tone-picker cort-ai-full" data-writing-tones
    data-tone-defaults="<?php echo esc_attr(wp_json_encode($tone_picker['defaults'])); ?>"
    data-tone-empty="<?php echo esc_attr($tone_picker['empty']); ?>"
    <?php if ($tone_picker['inherit']) : ?>data-tone-fallback="<?php echo esc_attr($tone_fallback); ?>"<?php endif; ?>
    aria-describedby="<?php echo esc_attr($tone_picker['id'] . '-help'); ?>">
    <legend><?php echo esc_html($tone_picker['label']); ?></legend>
    <p id="<?php echo esc_attr($tone_picker['id'] . '-help'); ?>" class="description">
        <?php esc_html_e('Select one or more writing tones to create a personalized and consistent editorial voice.', 'cort-ai-studio'); ?>
    </p>
    <div class="cort-ai-tone-chips">
        <?php foreach ($tone_labels as $tone_id => $tone_label) : ?>
            <label class="cort-ai-tone-chip">
                <input type="checkbox" name="<?php echo esc_attr($tone_picker['name']); ?>" value="<?php echo esc_attr($tone_id); ?>"
                    <?php checked(in_array($tone_id, $tone_picker['selected'], true)); ?>>
                <span class="cort-ai-tone-chip-label">
                    <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                    <span class="dashicons dashicons-yes" aria-hidden="true"></span>
                    <span data-tone-label><?php echo esc_html($tone_label); ?></span>
                </span>
            </label>
        <?php endforeach; ?>
    </div>
    <div class="cort-ai-tone-summary" role="status">
        <span class="cort-ai-pill" data-tone-count
            data-tone-singular="<?php esc_attr_e('%d tone selected', 'cort-ai-studio'); ?>"
            data-tone-plural="<?php esc_attr_e('%d tones selected', 'cort-ai-studio'); ?>">
            <?php echo esc_html(sprintf(_n('%d tone selected', '%d tones selected', $tone_count, 'cort-ai-studio'), $tone_count)); ?>
        </span>
        <p><strong><?php esc_html_e('Combined Editorial Voice', 'cort-ai-studio'); ?></strong>
            <span data-tone-voice><?php
                if ($tone_summary !== '' && $tone_count === 0) {
                    $tone_summary = sprintf($tone_fallback, $tone_summary);
                }
                echo esc_html($tone_summary ?: $tone_picker['empty']);
                ?></span>
        </p>
    </div>
    <div class="cort-ai-actions" data-tone-actions hidden>
        <button type="button" class="button" data-tone-clear><?php esc_html_e('Clear selection', 'cort-ai-studio'); ?></button>
        <button type="button" class="button" data-tone-restore><?php echo esc_html($tone_picker['restore']); ?></button>
    </div>
</fieldset>

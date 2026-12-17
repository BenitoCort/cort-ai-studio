<?php
use CortAIStudio\Settings;
use CortAIStudio\Usage;

defined('ABSPATH') || exit;

$module_header = [
    'title' => __('Settings', 'cort-ai-studio'),
    'description' => __('Set up OpenAI and define your editorial preferences.', 'cort-ai-studio'),
    'icon' => 'admin-settings',
    'accent' => 'slate',
];
?>
<hr class="wp-header-end">
<div class="wrap cort-ai cort-ai-module">
    <?php require __DIR__ . '/module-header.php'; ?>
    <?php if ($saved === 'success') : ?>
        <p class="cort-ai-notice cort-ai-notice--success" role="status"><?php esc_html_e('Settings saved.', 'cort-ai-studio'); ?></p>
    <?php elseif ($saved === 'key_error') : ?>
        <p class="cort-ai-notice cort-ai-notice--error" role="alert">
            <?php esc_html_e('Preferences saved. Check the format of the API key and enter it again.', 'cort-ai-studio'); ?>
        </p>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-cort-ai-settings>
        <input type="hidden" name="action" value="cort_ai_studio_save">
        <?php wp_nonce_field('cort_ai_studio_save'); ?>

        <div class="cort-ai-settings-grid">
            <section class="cort-ai-card cort-ai-settings-api">
                <div class="cort-ai-section-heading">
                    <h2 class="cort-ai-info"><span class="cort-ai-icon dashicons dashicons-admin-plugins" data-accent="slate" aria-hidden="true"></span><?php esc_html_e('OpenAI connection', 'cort-ai-studio'); ?></h2>
                </div>
                <div class="cort-ai-fields">
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-api-key"><?php esc_html_e('OpenAI API key', 'cort-ai-studio'); ?></label>
                        <input id="cort-api-key" type="password" name="api_key" autocomplete="new-password" maxlength="512"
                            placeholder="<?php echo esc_attr($configured ? '••••••••••••••••' : 'sk-proj-…'); ?>"
                            <?php disabled($config_key); ?>>
                        <?php if ($config_key) : ?>
                            <p class="description"><?php esc_html_e('Using CORT_AI_STUDIO_OPENAI_API_KEY from wp-config.php.', 'cort-ai-studio'); ?></p>
                        <?php elseif ($configured) : ?>
                            <p class="description"><?php esc_html_e('Enter a new key to replace the saved one.', 'cort-ai-studio'); ?></p>
                            <label class="cort-ai-checkbox"><input type="checkbox" name="remove_key" value="1"> <?php esc_html_e('Remove saved key', 'cort-ai-studio'); ?></label>
                        <?php else : ?>
                            <p class="description"><?php esc_html_e('Use a project API key from the OpenAI developer platform.', 'cort-ai-studio'); ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="cort-ai-field">
                        <label for="cort-model"><?php esc_html_e('Default text model', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-model', 'settings[model]', Settings::models(), $settings['model']); ?>
                    </div>
                    <div class="cort-ai-field">
                        <label for="cort-effort"><?php esc_html_e('Default reasoning', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-effort', 'settings[effort]', Settings::efforts($settings['model']), $settings['effort']); ?>
                    </div>
                </div>
                <div class="cort-ai-connection-test" id="cort-connection-test">
                    <button type="button" class="button" data-test>
                        <?php esc_html_e('Test Connection', 'cort-ai-studio'); ?>
                    </button>
                    <p class="cort-ai-connection cort-ai-pill cort-ai-pill--state" data-connection data-state="<?php echo esc_attr($connection['state']); ?>" role="status">
                        <?php echo esc_html($connection['label']); ?>
                    </p>
                    <p class="description"><?php esc_html_e('Checks the saved key and model access without generating content or using tokens.', 'cort-ai-studio'); ?></p>
                    <p class="description"><?php esc_html_e('Text, research, and image analysis use temporary OpenAI background storage.', 'cort-ai-studio'); ?>
                        <a href="https://developers.openai.com/api/docs/guides/your-data" target="_blank" rel="noopener noreferrer"><?php esc_html_e('OpenAI data controls', 'cort-ai-studio'); ?></a>
                    </p>
                    <dl class="cort-ai-diagnostic-fields" data-connection-checks hidden></dl>
                    <div class="cort-ai-diagnostic-stack" data-connection-errors aria-live="polite" hidden></div>
                </div>
            </section>

            <section class="cort-ai-card">
                <div class="cort-ai-section-heading">
                    <div class="cort-ai-info">
                        <span class="cort-ai-icon dashicons dashicons-images-alt2" data-accent="slate" aria-hidden="true"></span>
                        <div>
                            <h2><?php esc_html_e('Images and spending', 'cort-ai-studio'); ?></h2>
                            <p><?php echo esc_html(Settings::IMAGE_MODEL); ?></p>
                        </div>
                    </div>
                </div>
                <div class="cort-ai-fields">
                    <div class="cort-ai-field">
                        <label for="cort-image-size"><?php esc_html_e('Default orientation', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-image-size', 'settings[size]', Settings::sizes(), $settings['size']); ?>
                    </div>
                    <div class="cort-ai-field">
                        <label for="cort-image-quality"><?php esc_html_e('Default quality', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-image-quality', 'settings[quality]', Settings::qualities(), $settings['quality']); ?>
                    </div>
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-image-style"><?php esc_html_e('Visual style', 'cort-ai-studio'); ?></label>
                        <textarea id="cort-image-style" name="settings[style]" rows="3" maxlength="700"
                            placeholder="<?php esc_attr_e('Editorial photography, natural light, no visible text.', 'cort-ai-studio'); ?>"><?php echo esc_textarea($settings['style']); ?></textarea>
                    </div>
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-budget"><?php esc_html_e('Estimated spending limit per generation (USD)', 'cort-ai-studio'); ?></label>
                        <input id="cort-budget" name="settings[budget]" type="number" min="0" max="1000" step="0.000001"
                            value="<?php echo esc_attr((string) $settings['budget']); ?>" aria-describedby="cort-budget-help">
                        <p id="cort-budget-help" class="description"><?php esc_html_e('Used by Blog Writer, Page Builder and SEO Optimizer before billable requests. Enter 0 to disable this limit.', 'cort-ai-studio'); ?></p>
                    </div>
                </div>
            </section>
        </div>

        <section class="cort-ai-card">
            <div class="cort-ai-section-heading">
                <h2 class="cort-ai-info"><span class="cort-ai-icon dashicons dashicons-id-alt" data-accent="slate" aria-hidden="true"></span><?php esc_html_e('Website Content Profile', 'cort-ai-studio'); ?></h2>
                <p><?php esc_html_e('Use confirmed business details that can be sent to OpenAI when drafting an article.', 'cort-ai-studio'); ?></p>
            </div>
            <div class="cort-ai-fields">
                <?php foreach (Settings::profile_fields() as $field => [$label, $type, $limit]) :
                    $id = 'cort-profile-' . $field;
                    $name = 'settings[profile][' . $field . ']';
                    $value = $settings['profile'][$field];
                    ?>
                    <div class="cort-ai-field <?php echo in_array($field, ['business_description', 'editorial_instructions'], true) ? 'cort-ai-full' : ''; ?>">
                        <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
                        <?php if ($type === 'textarea') : ?>
                            <textarea id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" rows="3"
                                maxlength="<?php echo (int) $limit; ?>"><?php echo esc_textarea($value); ?></textarea>
                        <?php elseif ($type === 'language') : ?>
                            <?php $this->select($id, $name, Settings::languages(), $value); ?>
                        <?php else : ?>
                            <input id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" type="<?php echo esc_attr($type); ?>"
                                maxlength="<?php echo (int) $limit; ?>" value="<?php echo esc_attr($value); ?>">
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php
                $tone_picker = [
                    'id' => 'cort-profile-tones',
                    'name' => 'settings[default_writing_tones][]',
                    'label' => __('Default writing tones for AI Blog Writer', 'cort-ai-studio'),
                    'selected' => $settings['default_writing_tones'],
                    'defaults' => $settings['default_writing_tones'],
                    'inherit' => false,
                    'empty' => __('No default tones', 'cort-ai-studio'),
                    'restore' => __('Restore saved tones', 'cort-ai-studio'),
                ];
                require __DIR__ . '/writing-tones.php';
                ?>
            </div>
        </section>

        <details class="cort-ai-card cort-ai-pricing cort-ai-disclosure">
            <summary><span class="cort-ai-icon dashicons dashicons-money-alt" data-accent="slate" aria-hidden="true"></span><?php esc_html_e('Cost estimate rates', 'cort-ai-studio'); ?></summary>
            <p>
                <?php esc_html_e('Values are in USD. Per-image planning estimates are used for spending checks. The recorded subtotal uses reported usage.', 'cort-ai-studio'); ?>
                <a href="https://developers.openai.com/api/docs/pricing" target="_blank" rel="noopener noreferrer"><?php esc_html_e('OpenAI pricing', 'cort-ai-studio'); ?></a>
            </p>
            <div class="cort-ai-fields">
                <?php foreach (Usage::labels() as $key => $label) :
                    $id = 'cort-rate-' . $key;
                    ?>
                    <div class="cort-ai-field">
                        <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
                        <input id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr('settings[rates][' . $key . ']'); ?>"
                            type="number" step="0.000001" min="0" max="<?php echo $key === 'web_call' ? '100' : '10000'; ?>"
                            value="<?php echo esc_attr((string) $settings['rates'][$key]); ?>">
                    </div>
                <?php endforeach; ?>
            </div>
        </details>

        <div class="cort-ai-submit cort-ai-card cort-ai-action-bar"><?php submit_button(__('Save settings', 'cort-ai-studio'), 'primary', 'submit', false); ?></div>
    </form>
    <details class="cort-ai-card cort-ai-disclosure cort-ai-history" data-error-history>
        <summary><span class="cort-ai-icon dashicons dashicons-clipboard" data-accent="slate" aria-hidden="true"></span><?php esc_html_e('Error History', 'cort-ai-studio'); ?></summary>
        <p><?php esc_html_e('The site keeps its latest 100 diagnostic reports. Only site administrators can view or clear them here.', 'cort-ai-studio'); ?></p>
        <div class="cort-ai-actions" data-history-filters hidden>
            <label><?php esc_html_e('Module', 'cort-ai-studio'); ?> <select data-module></select></label>
            <label><?php esc_html_e('Error type', 'cort-ai-studio'); ?> <select data-category></select></label>
            <button class="button" type="button" data-history-refresh><?php esc_html_e('Refresh', 'cort-ai-studio'); ?></button>
            <button class="button" type="button" data-history-clear><?php esc_html_e('Clear Error History', 'cort-ai-studio'); ?></button>
        </div>
        <div class="cort-ai-notice cort-ai-actions" data-history-confirm hidden>
            <span><?php esc_html_e('Remove all diagnostic reports from Error History?', 'cort-ai-studio'); ?></span>
            <button class="button" type="button" data-history-remove><?php esc_html_e('Clear reports', 'cort-ai-studio'); ?></button>
            <button class="button" type="button" data-history-keep><?php esc_html_e('Keep reports', 'cort-ai-studio'); ?></button>
        </div>
        <p data-history-status role="status"></p>
        <div class="cort-ai-diagnostic-stack" data-history-list></div>
    </details>
</div>

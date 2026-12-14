<?php
defined('ABSPATH') || exit;

$module_header = [
    'title' => __('Coming Soon', 'cort-ai-studio'),
    'icon' => 'admin-tools',
    'accent' => 'slate',
];
?>
<hr class="wp-header-end">
<div class="wrap cort-ai cort-ai-module">
    <?php require __DIR__ . '/module-header.php'; ?>
    <div class="cort-ai-card cort-ai-empty cort-ai-coming-soon">
        <span class="cort-ai-icon dashicons dashicons-clock" aria-hidden="true"></span>
        <p><?php esc_html_e('More AI-powered WordPress tools are coming soon.', 'cort-ai-studio'); ?></p>
    </div>
</div>

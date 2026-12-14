<?php
defined('ABSPATH') || exit;

$can_return_to_dashboard = \CortAIStudio\Plugin::can_write();
$module_links = $module_header['links'] ?? [];
?>
<header class="cort-ai-card cort-ai-card--dark cort-ai-module-header" data-accent="<?php echo esc_attr($module_header['accent']); ?>">
    <div class="cort-ai-module-identity">
        <span class="cort-ai-icon dashicons dashicons-<?php echo esc_attr($module_header['icon']); ?>"
            data-accent="<?php echo esc_attr($module_header['accent']); ?>" aria-hidden="true"></span>
        <div>
            <h1><?php echo esc_html($module_header['title']); ?></h1>
            <?php if (!empty($module_header['description'])) : ?>
                <p><?php echo esc_html($module_header['description']); ?></p>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($can_return_to_dashboard || $module_links) : ?>
        <div class="cort-ai-actions">
            <?php if ($can_return_to_dashboard) : ?>
                <a class="button cort-ai-button cort-ai-back-link" href="<?php echo esc_url(admin_url('admin.php?page=cort-ai-studio')); ?>">
                    <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                    <?php esc_html_e('Dashboard', 'cort-ai-studio'); ?>
                </a>
            <?php endif; ?>
            <?php foreach ($module_links as [$url, $label]) : ?>
                <a class="button cort-ai-button" href="<?php echo esc_url($url); ?>"><?php echo esc_html($label); ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</header>

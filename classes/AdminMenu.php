<?php

namespace FlyntComponentsOverview;

defined('ABSPATH') || exit;

final class AdminMenu
{
    public const MENU_SLUG = 'flyntComponentsOverview';
    public const VIEW_NONCE_ACTION = 'components_overview_view';
    public const VIEW_NONCE_NAME = '_components_overview_nonce';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'addAdminMenu']);
        add_filter(
            'set_screen_option_components_overview_posts_per_page',
            [self::class, 'setScreenOption'],
            10,
            3
        );
        add_action('admin_enqueue_scripts', [self::class, 'enqueueAssets']);
    }

    public static function getViewUrl(array $args = []): string
    {
        $args = ['page' => self::MENU_SLUG] + $args + self::getViewContext();
        $args[self::VIEW_NONCE_NAME] = wp_create_nonce(self::VIEW_NONCE_ACTION);

        return add_query_arg(
            map_deep($args, static fn($value) => is_string($value) ? urlencode($value) : $value),
            admin_url('admin.php')
        );
    }

    public static function getPostTypeViews(array $counts, string $current, bool $isSearch, array $args = []): array
    {
        $views = [];
        foreach ($counts as $postType => $count) {
            $isAll = $postType === 'any';
            if (!$isAll && $count === 0) {
                continue;
            }

            $label = $isAll
                ? __('All', 'components-overview-flynt')
                : (get_post_type_object($postType)->labels->name ?? $postType);
            $views[$postType] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%d)</span></a>',
                esc_url(self::getViewUrl($isAll ? $args : $args + ['postType' => $postType])),
                $current === $postType && !($isAll && $isSearch) ? ' class="current"' : '',
                esc_html($label),
                $count
            );
        }
        return $views;
    }

    public static function getViewContext(): array
    {
        $context = [];
        wp_parse_str((string) wp_parse_url(add_query_arg([]), PHP_URL_QUERY), $context);
        if (($context['page'] ?? '') !== self::MENU_SLUG) {
            return [];
        }

        $remove = array_merge(wp_removable_query_args(), [
            'page', 'layoutName', 'postType', 's', 'paged', 'orderby', 'order',
            'action', 'action2', '_wpnonce', '_wp_http_referer', '_wp_original_http_referer',
            'redirect_to', self::VIEW_NONCE_NAME,
        ]);
        $context = array_diff_key($context, array_flip($remove));
        foreach ($context as $name => $value) {
            if (
                !is_string($value)
                || !preg_match('/^[a-z0-9_-]+$/iD', (string) $name)
                || preg_match('/(?:^|_)nonce$/i', (string) $name)
            ) {
                unset($context[$name]);
            }
        }

        return $context;
    }

    public static function addAdminMenu(): void
    {
        $menuPage = add_menu_page(
            __('Components Overview for Flynt', 'components-overview-flynt'),
            __('Components Overview for Flynt', 'components-overview-flynt'),
            'manage_options',
            self::MENU_SLUG,
            [self::class, 'renderAdminPage'],
            // WordPress 7.2+ maps this to core-admin/info. Use that name directly once our minimum is 7.2.
            'dashicons-info-outline',
            85
        );

        add_action('load-' . $menuPage, [self::class, 'addScreenOptions']);
        add_action('load-' . $menuPage, [self::class, 'maybeRedirect']);
    }

    public static function enqueueAssets(string $hook): void
    {
        if ($hook !== 'toplevel_page_' . self::MENU_SLUG) {
            return;
        }

        $baseUrl = plugin_dir_url(FLYNT_COMPONENTS_OVERVIEW_PLUGIN_FILE);
        wp_enqueue_script_module(
            'components-overview-flynt',
            $baseUrl . 'assets/admin.js',
            ['@wordpress/a11y'],
            (string) filemtime(Plugin::getPluginRootDir() . 'assets/admin.js')
        );
        add_filter('script_module_data_components-overview-flynt', static fn(array $data): array => [
            'endpoint' => rest_url(RestApi::REST_NAMESPACE . '/table'),
            'nonce' => wp_create_nonce('wp_rest'),
            'language' => apply_filters('wpml_current_language', null),
            'locale' => determine_locale(),
            'loaded' => __('List loaded.', 'components-overview-flynt'),
            'notLoaded' => __('The list has not loaded.', 'components-overview-flynt'),
            'error' => __('The list could not be loaded.', 'components-overview-flynt'),
            'reload' => __('Reload the page.', 'components-overview-flynt'),
            'reopen' => __('Reopen Components Overview for Flynt from the admin menu.', 'components-overview-flynt'),
            'filtersLoaded' => __('Filters loaded.', 'components-overview-flynt'),
            'filtersError' => __('Filters could not be loaded.', 'components-overview-flynt'),
        ] + $data);
        wp_enqueue_style(
            'components-overview-flynt',
            $baseUrl . 'assets/admin.css',
            [],
            (string) filemtime(Plugin::getPluginRootDir() . 'assets/admin.css')
        );
    }

    public static function addScreenOptions(): void
    {
        $option = 'per_page';
        $args = [
            'label' => __('Number of items per page', 'components-overview-flynt'),
            'default' => 20,
            'option' => 'components_overview_posts_per_page'
        ];
        add_screen_option($option, $args);
    }

    public static function setScreenOption($status, $option, $value): mixed
    {
        if ($option !== 'components_overview_posts_per_page' || $status !== false) {
            return $status;
        }
        if (
            !is_int($value)
            && (!is_string($value) || !preg_match('/^[0-9]+$/D', $value))
        ) {
            return false;
        }

        $value = (int) $value;
        return $value >= 1 && $value <= 999 ? $value : false;
    }

    public static function checkViewNonce(): void
    {
        $nonce = '';
        if (
            isset($_REQUEST[self::VIEW_NONCE_NAME])
            && is_string($_REQUEST[self::VIEW_NONCE_NAME])
        ) {
            $nonce = sanitize_text_field(wp_unslash($_REQUEST[self::VIEW_NONCE_NAME]));
        }
        if (!wp_verify_nonce($nonce, self::VIEW_NONCE_ACTION)) {
            wp_nonce_ays(self::VIEW_NONCE_ACTION);
            exit;
        }
    }

    public static function renderAdminPage(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(
                esc_html__('You are not allowed to access this page.', 'components-overview-flynt'),
                '',
                ['response' => 403]
            );
            return;
        }

        self::checkViewNonce();

        RenderAdminPage::page();
    }

    public static function maybeRedirect(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(
                esc_html__('You are not allowed to access this page.', 'components-overview-flynt'),
                '',
                ['response' => 403]
            );
            return;
        }

        // Keep the native menu link as an entry point, without accepting unsigned view parameters.
        if ($_GET === ['page' => self::MENU_SLUG]) {
            wp_safe_redirect(self::getViewUrl());
            exit;
        }

        $action = isset($_GET['action']) && is_string($_GET['action'])
            ? sanitize_key(wp_unslash($_GET['action']))
            : '';
        if ($action === 'refreshlayoutcache') {
            check_admin_referer('components_overview_refresh_layout_cache');

            $flexibleContentLayouts = FlexibleContentLayouts::getInstance();
            $flexibleContentLayouts->deleteTransients();

            wp_safe_redirect(self::getViewUrl());
            exit;
        }

        self::checkViewNonce();

        $isEmptyLayoutName = isset($_GET['layoutName']) && $_GET['layoutName'] === '';
        if (!$isEmptyLayoutName) {
            return;
        }

        $url = self::getViewUrl();
        if (isset($_GET['postType']) && is_string($_GET['postType'])) {
            $postType = sanitize_text_field(wp_unslash($_GET['postType']));
            if ($postType === 'any' || post_type_exists($postType)) {
                $url = add_query_arg('postType', $postType, $url);
            }
        }

        wp_safe_redirect($url);
        exit;
    }
}

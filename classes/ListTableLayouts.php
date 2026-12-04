<?php

namespace FlyntComponentsOverview;

use WP_List_Table;

defined('ABSPATH') || exit;

if (!class_exists('WP_List_Table')) {
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}

final class ListTableLayouts extends WP_List_Table
{
    private string $postTypeFilter;
    private string $search;
    private string $orderby;
    private string $order;
    private bool $loading = false;
    private ?array $viewCounts = null;

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- checkViewNonce() verifies this request.
    public function __construct()
    {
        AdminMenu::checkViewNonce();

        parent::__construct([
            'singular' => __('Component Overview for Flynt', 'components-overview-flynt'),
            'plural' => __('Components Overview for Flynt', 'components-overview-flynt'),
            'ajax' => false
        ]);

        $postType = isset($_GET['postType']) && is_string($_GET['postType'])
            ? sanitize_text_field(wp_unslash($_GET['postType']))
            : '';
        $this->postTypeFilter = $postType === 'any' || post_type_exists($postType) ? $postType : '';

        $this->search = isset($_GET['s']) && is_string($_GET['s'])
            ? sanitize_text_field(wp_unslash($_GET['s']))
            : '';

        $orderby = isset($_GET['orderby']) && is_string($_GET['orderby'])
            ? sanitize_text_field(wp_unslash($_GET['orderby']))
            : '';
        $this->orderby = array_key_exists($orderby, $this->get_sortable_columns()) ? $orderby : '';

        $order = isset($_GET['order']) && is_string($_GET['order'])
            ? strtolower(sanitize_text_field(wp_unslash($_GET['order'])))
            : 'asc';
        $this->order = $order === 'desc' ? 'desc' : 'asc';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    public function getPostTypeFilter(): string
    {
        return $this->postTypeFilter;
    }

    public function getSearchQuery(): string
    {
        return $this->search;
    }

    public function isLoading(): bool
    {
        return $this->loading;
    }

    public function hasCachedViews(): bool
    {
        return $this->getViewCounts(true) !== null;
    }

    private function getViewCounts(bool $cachedOnly = false): ?array
    {
        if ($this->viewCounts !== null) {
            return $this->viewCounts;
        }

        $catalog = FlexibleContentLayouts::getInstance();
        $counts = [];
        foreach (array_merge(['any'], $catalog->getPostTypesWithLayouts()) as $postType) {
            $layouts = $cachedOnly
                ? $catalog->getCachedLayoutsFromPostType($postType)
                : $catalog->getLayoutsFromPostType($postType);
            if ($layouts === null) {
                return null;
            }
            $counts[$postType] = count($layouts);
        }
        return $this->viewCounts = $counts;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function get_views()
    {
        return AdminMenu::getPostTypeViews(
            $this->getViewCounts(),
            $this->postTypeFilter ?: 'any',
            $this->search !== ''
        );
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function column_default($item, $column_name)
    {
        switch ($column_name) {
            case 'layout':
                $args = ['layoutName' => $item['name']];
                if ($this->postTypeFilter !== '' && $this->postTypeFilter !== 'any') {
                    $args['postType'] = $this->postTypeFilter;
                }
                $href = AdminMenu::getViewUrl($args);
                $actions = [
                    'view' => sprintf(
                        '<a href="%s">%s</a>',
                        esc_url($href),
                        __('View where used', 'components-overview-flynt')
                    ),
                ];

                $title = $item['label'] ?? $item['name'];
                echo '<strong>';
                printf(
                    '<a class="row-title" href="%s" aria-label="%s">%s</a>',
                    esc_url($href),
                    esc_attr(sprintf(
                        /* translators: %s: Component label. */
                        __('View where %s is used', 'components-overview-flynt'),
                        wp_strip_all_tags($title)
                    )),
                    wp_kses_post($title)
                );
                echo "</strong>\n";
                echo wp_kses_post($this->row_actions($actions));
                return;
            case 'name':
                return '<code class="components-overview-name">' . esc_html($item['name']) . '</code>';
            default:
                return '';
        }
    }

    public function display()
    {
        if ($this->loading) {
            echo '<span class="screen-reader-text" role="status" data-initial-label>'
                . esc_html__('Loading components…', 'components-overview-flynt') . '</span>';
        }
        parent::display();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function display_rows_or_placeholder()
    {
        if (!$this->loading) {
            parent::display_rows_or_placeholder();
            return;
        }

        $rows = min(3, $this->get_items_per_page('components_overview_posts_per_page'));
        for ($row = 0; $row < $rows; $row++) {
            ?>
            <tr class="components-overview-loading-row" aria-hidden="true">
                <td class="column-layout column-primary">
                    <span class="components-overview-placeholder" aria-hidden="true"></span>
                    <span class="components-overview-placeholder components-overview-placeholder-short"
                        aria-hidden="true"></span>
                </td>
                <td class="column-name">
                    <span class="components-overview-placeholder" aria-hidden="true"></span>
                </td>
            </tr>
            <?php
        }
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function handle_row_actions($item, $column_name, $primary)
    {
        // The primary column's row_actions() already includes the native responsive toggle.
        return '';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function get_columns()
    {
        return [
            'layout' => __('Component', 'components-overview-flynt'),
            'name' => __('Internal name', 'components-overview-flynt'),
        ];
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function get_sortable_columns()
    {
        return [
            'layout' => ['layout', false],
        ];
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function prepare_items(bool $cachedOnly = false): void
    {
        $this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns()];
        $currentPostType = $this->postTypeFilter ?: 'any';
        $catalog = FlexibleContentLayouts::getInstance();
        // A cache miss must not start expensive usage queries during the initial page request.
        $allLayouts = $cachedOnly
            ? $catalog->getCachedLayoutsFromPostType($currentPostType)
            : $catalog->getLayoutsFromPostType($currentPostType);
        $this->loading = $allLayouts === null;
        if ($this->loading) {
            return;
        }
        $perPage = $this->get_items_per_page('components_overview_posts_per_page');

        if ($this->search !== '') {
            $pattern = '/' . preg_quote($this->search, '/') . '/iu';
            $allLayouts = array_filter($allLayouts, static function (array $item) use ($pattern): bool {
                $label = wp_specialchars_decode(wp_strip_all_tags($item['label'] ?? $item['name']), ENT_QUOTES);
                return preg_match($pattern, $label) === 1 || preg_match($pattern, $item['name']) === 1;
            });
        }

        if ($this->orderby === 'layout') {
            $order = $this->order;
            usort($allLayouts, static function (array $a, array $b) use ($order): int {
                $comparison = ($a['label'] ?? $a['name']) <=> ($b['label'] ?? $b['name']);
                return $order === 'asc' ? $comparison : -$comparison;
            });
        }

        // Calculate total items after search filtering
        $totalItems = count($allLayouts);

        $this->set_pagination_args([
            'total_items' => (int) $totalItems,
            'per_page' => (int) $perPage,
            'total_pages' => (int) ceil($totalItems / $perPage),
        ]);

        // Native get_pagenum() can only clamp the requested page after the filtered total is known.
        $offset = ($this->get_pagenum() - 1) * $perPage;
        $this->items = array_slice($allLayouts, $offset, $perPage);
    }
}

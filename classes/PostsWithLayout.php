<?php

namespace FlyntComponentsOverview;

use WP_Query;

defined('ABSPATH') || exit;

final class PostsWithLayout
{
    public function get(
        string $layoutName,
        array $fieldGroups,
        string $postType = 'any',
        int $postsPerPage = 20,
        int $page = 1,
        string $orderby = 'post_date',
        string $order = 'desc',
        string $search = ''
    ): WP_Query {
        return $this->query($layoutName, $fieldGroups, $postType, [
            'posts_per_page' => $postsPerPage,
            'paged' => min($page, intdiv(PHP_INT_MAX, max(1, $postsPerPage))),
            'orderby' => in_array($orderby, ['post_date', 'post_title', 'post_type'], true)
                ? [$orderby => $order, 'ID' => $order]
                : $orderby,
            'order' => $order,
            's' => $search,
        ]);
    }

    public function getCount(
        string $layoutName,
        array $fieldGroups,
        string $postType,
        ?string $search,
        bool $existsOnly = false
    ): int {
        $query = $this->query($layoutName, $fieldGroups, $postType, [
            'posts_per_page' => 1,
            'no_found_rows' => $existsOnly,
            'fields' => 'ids',
            'orderby' => 'none',
            's' => $search,
        ]);
        return $existsOnly ? $query->post_count : $query->found_posts;
    }

    private function query(string $layoutName, array $fieldGroups, string $postType, array $args): WP_Query
    {
        $postTypes = $this->getPostTypes($postType);
        $metaQuery = $this->getMetaQuery($layoutName, $fieldGroups);
        if ($postTypes === [] || $metaQuery === []) {
            // WordPress treats either empty argument as an unrestricted filter, not as "no matches".
            $query = new WP_Query();
            $query->posts = [];
            return $query;
        }

        return new WP_Query([
            'post_type' => $postTypes,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required serialized ACF layout lookup.
            'meta_query' => $metaQuery,
        ] + $args);
    }

    public function getVisiblePostSql(string $postType): ?string
    {
        $postTypes = $this->getPostTypes($postType);
        if ($postTypes === []) {
            return '';
        }

        $query = new WP_Query();
        // Use the same status, capability, and language SQL as native post queries.
        $shortCircuited = false;
        $skipQuery = static function ($posts, WP_Query $currentQuery) use ($query, &$shortCircuited) {
            if ($currentQuery !== $query) {
                return $posts;
            }
            $shortCircuited = $posts !== null;
            $currentQuery->set('cache_results', false);
            return [];
        };
        add_filter('posts_pre_query', $skipQuery, PHP_INT_MAX, 2);
        try {
            $query->query([
                'post_type' => $postTypes,
                'nopaging' => true,
                'fields' => 'ids',
                'orderby' => 'none',
                'no_found_rows' => true,
                'cache_results' => false,
            ]);
        } finally {
            remove_filter('posts_pre_query', $skipQuery, PHP_INT_MAX);
        }

        return $shortCircuited ? null : $query->request;
    }

    public function getUsedLayouts(array $fieldGroups, ?string $postSql): ?array
    {
        global $wpdb;

        if ($postSql === null) {
            return null;
        }
        if ($fieldGroups === [] || $postSql === '') {
            return [];
        }

        $registered = array_map(
            static fn(array $layouts): array => array_column($layouts, 'name', 'name'),
            $fieldGroups
        );
        $keys = implode(', ', array_fill(0, count($fieldGroups), '%s'));
        $usage = [];
        $after = 0;
        $batchSize = 1000;
        do {
            // Dynamic key placeholders and core-generated subquery.
            // phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
            $selector = $wpdb->prepare(
                "SELECT meta_id, meta_key, meta_value FROM %i WHERE meta_id > %d AND meta_key IN ($keys)",
                $wpdb->postmeta,
                $after,
                ...array_keys($fieldGroups)
            );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Scan only the relevant metadata, in bounded batches.
            $rows = $wpdb->get_results(
                "$selector AND post_id IN (SELECT ID FROM ($postSql) AS visible_posts)
                ORDER BY meta_id LIMIT $batchSize"
            );
            // phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
            if ($wpdb->last_error !== '') {
                return null;
            }

            foreach ($rows as $row) {
                $after = (int) $row->meta_id;
                $value = (string) $row->meta_value;
                if (!isset($fieldGroups[$row->meta_key]) || !str_starts_with($value, 'a:')) {
                    continue;
                }
                // ACF saves layout names as a serialized list of strings. Skip malformed legacy values.
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Do not instantiate objects.
                $names = @unserialize($value, ['allowed_classes' => false, 'max_depth' => 2]);
                if (!is_array($names) || !array_is_list($names)) {
                    continue;
                }
                foreach ($names as $name) {
                    if (is_string($name) && isset($registered[$row->meta_key][$name])) {
                        $usage[$row->meta_key][$name] = true;
                    }
                }
            }
        } while (count($rows) === $batchSize);

        return $usage;
    }

    private function getMetaQuery(string $layoutName, array $fieldGroups): array
    {
        $metaQuery = [];
        foreach ($fieldGroups as $fieldGroup => $layouts) {
            foreach ($layouts as $layout) {
                if ($layout['name'] === $layoutName) {
                    $metaQuery[] = [
                        'key' => $fieldGroup,
                        'value' => serialize($layoutName),
                        'compare' => 'LIKE',
                        'type' => 'BINARY',
                    ];
                    break;
                }
            }
        }
        return $metaQuery === [] ? [] : ['relation' => 'OR'] + $metaQuery;
    }

    private function getPostTypes(string $postType): array
    {
        return $postType === 'any'
            ? FlexibleContentLayouts::getInstance()->getPostTypesWithLayouts()
            : [$postType];
    }
}

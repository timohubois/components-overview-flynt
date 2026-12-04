<?php

namespace FlyntComponentsOverview;

defined('ABSPATH') || exit;

final class FlexibleContentLayouts
{
    private ?array $postTypesWithLayouts = null;
    private ?array $fieldGroups = null;
    private array $postTypeLayouts = [];
    private ?string $cacheGeneration = null;
    private static ?FlexibleContentLayouts $instance = null;

    public const TRANSIENT_BASE_NAME = 'flynt_components_overview_flexibleContentLayouts_';
    public const TRANSIENT_EXPIRATION = WEEK_IN_SECONDS;

    public static function getInstance(): FlexibleContentLayouts
    {
        return self::$instance ??= new self();
    }

    public function getPostTypesWithLayouts(): array
    {
        return $this->postTypesWithLayouts ??= $this->findPostTypes();
    }

    public function getCachedLayoutsFromPostType(string $postType = 'any'): ?array
    {
        return $this->loadLayouts($postType, false);
    }

    public function getLayoutsFromPostType(string $postType = 'any'): array
    {
        return $this->loadLayouts($postType, true) ?? [];
    }

    private function loadLayouts(string $postType, bool $rebuild): ?array
    {
        if ($this->cacheGeneration === null) {
            $generationKey = self::TRANSIENT_BASE_NAME . '.generation';
            $generation = get_transient($generationKey);
            if (!is_string($generation) || $generation === '') {
                if (!$rebuild) {
                    return null;
                }
                $generation = wp_generate_uuid4();
                set_transient($generationKey, $generation, self::TRANSIENT_EXPIRATION);
            }
            $this->cacheGeneration = $generation;
        }

        global $wpdb;
        $postsWithLayout = new PostsWithLayout();
        $postSql = $postsWithLayout->getVisiblePostSql($postType);
        // Use the same filtered SQL for the cache key and the usage scan.
        $context = md5(serialize([
            $postSql === null ? null : $wpdb->remove_placeholder_escape($postSql),
            determine_locale(),
            $this->cacheGeneration,
        ]));
        $transientKey = self::TRANSIENT_BASE_NAME . $postType . '.' . $context;

        if (isset($this->postTypeLayouts[$transientKey])) {
            return $this->postTypeLayouts[$transientKey];
        }
        $postTypeLayouts = get_transient($transientKey);
        if (is_array($postTypeLayouts)) {
            $this->postTypeLayouts[$transientKey] = $postTypeLayouts;
            return $postTypeLayouts;
        }

        if (!$rebuild) {
            return null;
        }

        $fieldGroupsLayouts = $this->getFieldGroupLayouts();
        $usage = $postsWithLayout->getUsedLayouts($fieldGroupsLayouts, $postSql);
        $postTypeLayouts = [];
        foreach ($fieldGroupsLayouts as $fieldGroup => $layouts) {
            foreach ($layouts as $layout) {
                $name = $layout['name'];
                // Preserve registration order and precedence for duplicate names. If a custom query
                // filter makes the batch SQL unusable, let WordPress run the individual lookups.
                $used = $usage === null
                    ? $postsWithLayout->getCount(
                        $name,
                        [$fieldGroup => [$layout]],
                        $postType,
                        null,
                        existsOnly: true
                    ) > 0
                    : isset($usage[$fieldGroup][$name]);
                if ($used) {
                    $postTypeLayouts[$name] = $layout;
                }
            }
        }

        if ($usage !== null) {
            set_transient($transientKey, $postTypeLayouts, self::TRANSIENT_EXPIRATION);
        }
        return $this->postTypeLayouts[$transientKey] = $postTypeLayouts;
    }

    public function getFieldGroupLayouts(): array
    {
        return $this->fieldGroups ??= $this->findFieldGroupLayouts();
    }

    private function findPostTypes(): array
    {
        $postTypes = [];
        $acfFieldGroups = acf_get_field_groups();
        $allPostTypes = get_post_types(['public' => true], 'names');

        foreach ($acfFieldGroups as $fieldGroup) {
            foreach ($allPostTypes as $postType) {
                if ($this->fieldGroupAppliesToPostType($fieldGroup['location'] ?? [], $postType)) {
                    $postTypes[$postType] = $postType;
                }
            }
        }
        return array_values($postTypes);
    }

    private function fieldGroupAppliesToPostType(array $location, string $postType): bool
    {
        foreach ($location as $group) { // OR between groups
            foreach ($group as $rule) { // AND within group
                if ($rule['param'] !== 'post_type') {
                    continue;
                }
                $mismatch = match ($rule['operator']) {
                    '==' => $postType !== $rule['value'],
                    '!=' => $postType === $rule['value'],
                    default => false,
                };
                if ($mismatch) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    private function findFieldGroupLayouts(): array
    {
        $groups = [];
        foreach (acf_get_field_groups() as $fieldGroup) {
            if (!isset($fieldGroup['name'])) {
                continue;
            }

            foreach (acf_get_fields($fieldGroup['key']) ?: [] as $field) {
                if ($field['type'] !== 'flexible_content') {
                    continue;
                }
                foreach ($field['layouts'] ?? [] as $layout) {
                    if (isset($layout['name']) && is_string($layout['name']) && $layout['name'] !== '') {
                        $groups[$fieldGroup['name']][] = $layout;
                    }
                }
            }
        }
        return $groups;
    }

    public function deleteTransients(): void
    {
        // Expire every query context together; old entries retain their normal transient expiry.
        delete_transient(self::TRANSIENT_BASE_NAME . '.generation');
        $this->cacheGeneration = null;
        $this->postTypeLayouts = [];

        $this->postTypesWithLayouts = null;
        $this->fieldGroups = null;
    }
}

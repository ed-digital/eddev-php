<?php

use GraphQL\Deferred;
use WPGraphQL\Acf\FieldConfig;

class EDGraphQLReferences {
  private const TYPES = [
    'image' => 'MediaItem',
    'file' => 'MediaItem',
    'gallery' => 'MediaItem',
    'taxonomy' => 'TermNode',
    'post_object' => 'ContentNode',
    'relationship' => 'ContentNode',
    'page_link' => 'ContentNode',
  ];

  static function init() {
    // ACF registers connections before get_graphql_field_config and skips that filter for them.
    add_filter('wpgraphql/acf/field_type_resolve_type', static function ($type, $config, $field) {
      return $type ?? self::referenceType($field);
    }, 10, 3);
    add_filter('wpgraphql/acf/get_graphql_field_config', [self::class, 'configureField'], 10, 2);
    add_filter('graphql_NodeWithFeaturedImage_fields', [self::class, 'featuredImage'], 20);
  }

  private static function referenceType(array $field): ?string {
    if (isset($field['graphql_resolve_type'])) return null;
    return self::TYPES[$field['type']] ?? null;
  }

  static function configureField($config, FieldConfig $fieldConfig) {
    $field = $fieldConfig->get_acf_field();
    $type = self::referenceType($field);
    if (!$type || ($config['type'] ?? null) !== $type) return $config;

    $multiple = match ($field['type']) {
      'gallery', 'relationship' => true,
      'taxonomy' => in_array($field['field_type'] ?? 'checkbox', ['checkbox', 'multi_select'], true),
      default => !empty($field['multiple']),
    };

    $terms = $type === 'TermNode';
    $allowed = $terms ? WPGraphQL::get_allowed_taxonomies('objects') : WPGraphQL::get_allowed_post_types('objects');
    $selection = match ($type) {
      'MediaItem' => ['attachment'],
      'TermNode' => array_filter((array)($field['taxonomy'] ?? [])),
      default => array_filter((array)($field['post_type'] ?? [])),
    };
    $targets = $selection ? array_intersect_key($allowed, array_flip($selection)) : $allowed;
    $names = wp_list_pluck($targets, 'graphql_single_name');
    if (count($names) === 1) {
      $type = ucfirst(reset($names));
    } elseif (!$terms && $selection && count($names) > 1) {
      $type = $fieldConfig->get_graphql_field_group_type_name() . '_' . ucfirst($config['name']);
      $registry = $fieldConfig->get_registry()->get_type_registry();
      if (!$registry->has_type($type)) {
        register_graphql_union_type($type, [
          'typeNames' => $names,
          'resolveType' => static fn($post) => $registry->get_type($names[$post->post_type]),
        ]);
      }
    }

    $config['type'] = $multiple ? ['list_of' => ['non_null' => $type]] : $type;
    $resolve = $config['resolve'];
    $config['resolve'] = static function ($root, $args, $context, $info) use ($resolve, $multiple, $terms, $names) {
      $value = $resolve($root, $args, $context, $info);
      $ids = self::referenceIds($value, $terms ? 'term_id' : 'ID');
      if (!$ids) return null;

      $loader = $context->get_loader($terms ? 'term' : 'post');
      $loader->buffer($ids);
      return new Deferred(static function () use ($loader, $ids, $terms, $names, $multiple) {
        $nodes = [];
        foreach ($loader->load_many($ids) as $node) {
          if (!$node || !isset($names[$terms ? $node->taxonomyName : $node->post_type])) continue;
          if (!$multiple) return $node;
          $nodes[] = $node;
        }
        return $multiple ? $nodes : null;
      });
    };
    return $config;
  }

  private static function referenceIds($value, string $key): array {
    $values = is_array($value) && !isset($value[$key]) ? $value : [$value];
    $ids = [];
    foreach ($values as $item) {
      if (is_object($item)) $item = (array)$item;
      $id = is_array($item) ? ($item[$key] ?? null) : $item;
      if (is_numeric($id) && (int)$id > 0) $ids[] = (int)$id;
    }
    return $ids;
  }

  static function featuredImage(array $fields): array {
    if (empty($fields['featuredImage']['isConnectionField'])) return $fields;
    $image = $fields['featuredImage'];
    $image['type'] = 'MediaItem';
    unset($image['isConnectionField']);
    foreach (['resolve', 'previewResolve'] as $key) {
      if (!isset($image[$key])) continue;
      $resolve = $image[$key];
      $image[$key] = static fn(...$args) => $resolve(...$args)?->then(static fn($edge) => $edge['node'] ?? null);
    }
    $fields['featuredImage'] = $image;
    return $fields;
  }
}

EDGraphQLReferences::init();

<?php

use ED\FragmentLoader;
use ED\GraphQLQuery;

/**
 * Dynamic values are small inputs stored on a block (eg. an image ID), which are resolved through GraphQL
 * using a fragment, without needing an ACF field.
 *
 * They're stored in the block's `values` attribute, keyed by store name:
 *   { "headerImage": { "type": "image", "input": { "id": 123 } } }
 *
 * Once resolved, each entry gains an `output` key. The `input` is only included in the block editor, so that
 * configuration isn't exposed publicly.
 */
class EDDynamicValues {
  private static $types = [];

  static function init() {
    add_action('graphql_register_types', [__CLASS__, 'registerGraphQLTypes']);
  }

  static function register(string $name, array $args) {
    if (!preg_match('/^[a-z][A-Za-z0-9]*$/', $name)) {
      throw new InvalidArgumentException("Dynamic value names must be camelCase, but got \"$name\"");
    }
    if (!is_callable($args['resolve'] ?? null)) {
      throw new InvalidArgumentException("Dynamic value \"$name\" needs a 'resolve' function");
    }
    if (empty($args['type']) && empty($args['objectType'])) {
      throw new InvalidArgumentException("Dynamic value \"$name\" needs either a 'type' or an 'objectType'");
    }
    $defaultName = 'EDValue_' . ucfirst($name);
    self::$types[$name] = array_merge($args, [
      'type' => $args['type'] ?? $defaultName,
      'fragment' => $args['fragment'] ?? $defaultName,
    ]);
  }

  /** Returns a map of type name => fragment name, for use by codegen */
  static function getFragmentNames() {
    return array_map(fn($type) => $type['fragment'], self::$types);
  }

  static function registerGraphQLTypes() {
    if (!self::$types) return;

    $fields = [];
    foreach (self::$types as $name => $type) {
      if (isset($type['objectType'])) {
        register_graphql_object_type($type['type'], $type['objectType']);
      }
      $fields[$name] = [
        'type' => ['list_of' => $type['type']],
        'resolve' => function ($inputs, $args, $context, $info) use ($name, $type) {
          return array_map(function ($input) use ($name, $type, $context, $info) {
            try {
              return $type['resolve']($input, $context, $info);
            } catch (\Throwable $err) {
              // One bad value shouldn't take out the others
              graphql_debug("Failed to resolve dynamic value \"$name\": " . $err->getMessage());
              return null;
            }
          }, $inputs[$name] ?? []);
        }
      ];
    }

    register_graphql_object_type('EDDynamicValues', [
      'description' => 'Dynamic values stored on the block(s) currently being resolved. Each field returns one item per stored value.',
      'fields' => $fields
    ]);

    // The inputs come from the root value, which can only be supplied by internal graphql() calls.
    register_graphql_field('RootQuery', 'dynamicValues', [
      'type' => 'EDDynamicValues',
      'resolve' => fn($root) => is_array($root) ? ($root['dynamicValues'] ?? null) : null
    ]);
  }

  /**
   * Resolves the stored values of a single block, for use in the block editor. Includes the original inputs.
   */
  static function resolve($values) {
    $blocks = [['values' => $values]];
    self::resolveBlocks($blocks, true);
    return $blocks[0]['values'] ?? [];
  }

  /**
   * Resolves the stored values of every block in the tree, using a single query.
   * The inputs are removed, unless `$includeInputs` is set.
   */
  static function resolveBlocks(array &$blocks, bool $includeInputs = false) {
    $pending = [];
    self::collect($blocks, $pending, $includeInputs);
    if (!$pending) return;

    $inputs = [];
    $fragments = [];
    $selection = '';
    foreach ($pending as $name => $items) {
      $fragment = self::$types[$name]['fragment'];
      $inputs[$name] = array_map(fn($item) => $item['input'], $items);
      $fragments[] = $fragment;
      $selection .= " $name { ...$fragment }";
    }

    $query = new GraphQLQuery('dynamic-values');
    $query->queryText = "query DynamicValues { dynamicValues {{$selection} } }\n\n" . FragmentLoader::getFor($fragments);
    $query->rootValue = ['dynamicValues' => $inputs];
    $result = $query->getResult();

    foreach ($pending as $name => $items) {
      foreach ($items as $index => $_) {
        $pending[$name][$index]['value']['output'] = $result['data']['dynamicValues'][$name][$index] ?? null;
      }
    }
  }

  /**
   * Gathers the input of each resolvable value, along with a reference to the value itself, grouped by type.
   * Invalid entries are removed.
   */
  private static function collect(array &$blocks, array &$pending, bool $includeInputs) {
    foreach ($blocks as &$block) {
      if (isset($block['values'])) {
        $values = [];
        foreach (is_array($block['values']) ? $block['values'] : [] as $key => $value) {
          $name = is_array($value) ? ($value['type'] ?? null) : null;
          if (!is_string($name) || !isset($value['input'])) continue;

          $values[$key] = ['type' => $name, 'output' => null];
          if ($includeInputs) {
            $values[$key]['input'] = $value['input'];
          }
          if (isset(self::$types[$name]) && FragmentLoader::has(self::$types[$name]['fragment'])) {
            $pending[$name][] = ['input' => $value['input'], 'value' => &$values[$key]];
          }
        }
        $block['values'] = $values;
        unset($values);
      }
      if (isset($block['innerBlocks']) && is_array($block['innerBlocks'])) {
        self::collect($block['innerBlocks'], $pending, $includeInputs);
      }
    }
  }
}

EDDynamicValues::init();

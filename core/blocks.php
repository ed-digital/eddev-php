<?php

use ED\AssetManifest;
use ED\TemplateParts;
use WPGraphQL\Acf\Registry;

class EDBlocks {

  static $blocks;
  static $coreBlockTags = [];
  static $blockGroupTargets = [];

  static function init() {
    // Initial load of blocks
    self::loadBlocks();

    $config = new BlockQL();
    add_action('graphql_register_types', [$config, 'init']);
    add_action('wpgraphql/acf/type_registry/init', [$config, 'registerBlockFields']);
    add_filter('wpgraphql/acf/pre_get_node_acf_id', function ($id, $node) {
      return $node instanceof BlockQLRoot ? $node->id : $id;
    }, 10, 2);

    add_action('admin_init', function () {
      wp_add_inline_script('wp-block-editor', "window.ED_BLOCK_TAGS = " . json_encode(self::$coreBlockTags), 'after');
    });

    /**
     * A bit of a hack which allows the Taxonomy field to work with block previews in the editor.
     * This may be fixed by ACF in the future, but essentially the live-preview when editing ACF fields
     * from 'post meta' blocks which have load_terms breaks. This is because the field is trying to load
     * from the post, instead of loading from the parameters sent along with the preview request.
     */
    add_action('wp_ajax_acf/ajax/fetch-block', function () {
      $info = @json_decode(stripslashes($_POST['block']));
      if (!$info || !isset($info->name)) return;
      $block = self::$blocks[@$info->name];
      if (!$block || !isset($block['use_post_meta'])) return;
      if ($block['use_post_meta']) {
        add_filter('acf/load_field', function ($field) {
          $field['load_terms'] = false;
          $field['save_terms'] = false;
          return $field;
        });
      }
    }, -5);

    add_filter("acf/location/rule_values/type=block", function ($values, $rule) {
      $blocks = EDBlocks::$blocks;
      $options = [];

      foreach ($blocks as $block) {
        $group = ucfirst(explode("/", $block['id'])[0]);
        if (!isset($options[$group])) {
          $options[$group] = [];
        }
        $options[$group][$block['acfName']] = $block['title'] . " (" . $block['id'] . ")";
      }

      ksort($options);

      foreach ($options as $group => $opts) {
        asort($opts);
        $options[$group] = $opts;
      }

      return $options;
    }, 10, 2);

    add_filter('block_categories_all', function ($categories) {
      $categories[] = array(
        'slug' => 'layouts',
        'title' => 'Layout',
        'icon' => ''
      );
      return $categories;
    });

    add_action('admin_init', function () {
      add_filter('the_post', function ($post) {
        $post->post_content = str_replace('"mode":"edit"', '"mode":"preview"', $post->post_content);
        return $post;
      });
    });

    add_filter('block_editor_settings_all', function ($settings) {
      $settings['fontLibraryEnabled'] = false;
      $settings['enableOpenverseMediaCategory'] = false;
      return $settings;
    });

    add_filter('should_load_remote_block_patterns', '__return_false');

    add_filter('allowed_block_types_all', function ($types, $ctx) {
      // // Get the current template, if one exists.
      $post = $ctx->post;
      $templateName = @get_page_template_slug($_GET['post']);
      if (!$templateName) $templateName = "default";

      if ($templateName) {
        $templateName = str_replace("views/", "", str_replace(".tsx", "", $templateName));
      }

      // // Get all block types declared to ACF
      $blockTypes = acf_get_block_types();
      $allowedBlocks = array_keys(self::$coreBlockTags);

      foreach ($blockTypes as $name => $def) {
        if (!empty($post)) {
          // Exclude by post type, if a post type array has been specified
          if (@is_array(($def['types']))) {
            if (!in_array($post->post_type, $def['types'])) continue;
          }
          // Exclude by template
          if ($post->post_type === 'page') {
            if (@is_array($def['templates']) && @!in_array($templateName, $def['templates'])) {
              continue;
            }
          }
        }

        $allowedBlocks[] = $name;
      }

      $allowedBlocks[] = 'core/list-item';
      $allowedBlocks[] = "core/block";

      return $allowedBlocks;
    }, 2, 3);
  }

  static function getBlock($name, $fallback = false) {
    if (isset(self::$blocks[$name])) {
      return self::$blocks[$name];
    }
    if ($fallback) {
      return [
        'id' => $name
      ];
    }
    return null;
  }

  static function loadBlocks() {
    if (!function_exists("acf_register_block_type")) {
      return;
    }

    $themeInfo = EDThemeInfo::load();

    $version = @$themeInfo['version'];

    foreach ($themeInfo['blocks'] as $block) {
      // Skip _editor and _core
      if (preg_match("/^_[^\/]+$/", $block['id'])) continue;
      $block['supports']['jsx'] = true;
      $block['supports']['className'] = false;
      $block['supports']['customClassName'] = false;
      $block['supports']['style'] = false;
      // $block['supports']['customCSS'] = false;
      // ed_dump($block);
      $block['render_callback'] = ['EDBlocks', 'renderBlockJSON'];
      $block['use_post_meta'] = isset($block['postmeta']);
      if ($version) {
        $block['acf_block_version'] = 3;
        $block['api_version'] = 3;
      }
      $block['validate'] = true;
      $block['styles'] = isset($block['blockStyles']) ? $block['blockStyles'] : null;
      acf_register_block_type($block);
      self::$blocks[$block['acfName']] = $block;
    }
  }

  static function tagCoreBlocks($tags, $blocks) {
    $tags = is_array($tags) ? $tags : [$tags];
    foreach ($tags as $tag) {
      foreach ($blocks as $block) {
        self::$coreBlockTags[$block][] = $tag;
      }
    }
  }

  static function groupCoreBlocks($targetName, $blocks) {
    foreach ($blocks as $block) {
      self::$blockGroupTargets[$block] = $targetName;
    }
  }

  static function templateLock($lock) {
    if (@$lock['type']) {
      add_action('admin_init', function () use ($lock) {
        $postType = get_post_type_object($lock['type']);
        $postType->template = $lock['content'];
        $postType->template_lock = $lock['mode'] ?? 'all';
      });
    }
    if (@$lock['template']) {
      add_filter('block_editor_settings', function ($settings, $post) use ($lock) {
        if ($post->post_type === @$lock['type']) {
          $settings['template'] = $lock['content'];
          $settings['template_lock'] = 'all';
        } else if ($post->post_type === "page" && $lock['template']) {
          // Disabled, because not really possible atm...

          $templateName = @get_page_template_slug($post->ID);
          if (!$templateName) $templateName = "default";
          if ($templateName) {
            $templateName = str_replace("views/", "", str_replace(".tsx", "", $templateName));
          }

          if ($templateName === $lock['template']) {
            $settings['template'] = $lock['content'];
            $settings['template_lock'] = 'all';
          }
        }
        return $settings;
      }, 10, 2);
    }
  }

  // This function is used for block editor previews only
  // It should produce the same props that the frontend receives
  static function renderBlockJSON($args) {
    $block = self::$blocks[$args['name']];

    $fields = acf_get_block_fields($args);
    foreach ($fields as $field) {
      $args['data']["_{$field['name']}"] = $field['key'];
    }

    $result = BlockQL::runBlockQuery($block, [
      'id' => $args['id'],
      'name' => $args['name'],
      'data' => $args['data']
    ], 0);

    $result = is_array($result) ? $result : [];

    if (!empty($args['values'])) {
      $result['__values'] = EDDynamicValues::resolve($args['values']);
    }

    // Add the client ID to the result, so our JS code can pick it up in the editor.
    $result['__clientId'] = preg_replace("/^block_/", "", $args['id']);

    echo json_encode($result);
  }

  static function blockFieldName($name) {
    $parts = explode("/", str_replace("acf/", "", $name));
    $parts = array_map(function ($i) {
      return graphql_format_field_name($i);
    }, $parts);
    return implode("_", $parts);
  }

  protected static function parseBoolOrString($str, $default) {
    if ($str === 'true') return true;
    if ($str === 'false') return false;
    if ($str) return $str;
    return $default;
  }
}

class BlockQL {

  public $rules = [];

  static $totalCalls = 0;

  public function init() {
    $this->rules = $this->getBlockProcessingRules();

    add_action('graphql_return_response', function () {
      if (self::$totalCalls > 10 && count(QueryMonitor::$stack) === 1) {
        Console::warn("`contentBlocks` were selected " . self::$totalCalls . " times during this query. Performance may suffer, due to post_content parsing.");
      }
    }, 50, 0);

    // Register the root block query
    register_graphql_object_type('CurrentBlock', [
      "description" => "The current Gutenberg block in context.",
      "fields" => [
        'nothing' => [
          'type' => 'Int'
        ]
      ]
    ]);

    register_graphql_field('RootQuery', 'block', [
      'type' => ['non_null' => 'CurrentBlock'],
      'description' => "The current Gutenberg block in context.",
      'resolve' => function ($root, $args, $context, $info) {
        return new BlockQLRoot();
      }
    ]);

    register_graphql_scalar("ContentBlocks", [
      "description" => "Content blocks in ED.'s standard content blocks format.",
      "serialize" => function ($value) {
        return $value;
      },
      "parseValue" => function ($value) {
        return $value;
      },
      "parseLiteral" => function ($value) {
        return $value;
      }
    ]);

    register_graphql_scalar("Json", [
      "description" => "Any JSON data",
      "serialize" => function ($value) {
        return $value;
      },
      "parseValue" => function ($value) {
        return $value;
      },
      "parseLiteral" => function ($value) {
        return $value->value;
      }
    ]);

    register_graphql_interface_type('WithContentBlocks', [
      'fields' => [
        'contentBlocks' => [
          'type' => ['non_null' => 'ContentBlocks'],
          'description' => "The current Gutenberg block in context.",
          'args' => [
            'include' => [
              'type' => ['list_of' => ['non_null' => 'String']],
              'description' => 'Include only the matching blocks. You can specify a list of block names or tags, use flags as "key=value" pairs. Block names can use wildcards, like "blog/*".'
            ],
            'exclude' => [
              'type' => ['list_of' => ['non_null' => 'String']],
              'description' => 'Exclude only the matching blocks. You can specify a list of block names or tags, use flags as "key=value" pairs. Block names can use wildcards, like "blog/*".'
            ],
            'flattenExcluded' => [
              'type' => 'Boolean',
              'description' => 'When a block is excluded by a filter, replace it with its inner blocks.'
            ],
            'maxDepth' => [
              'type' => 'Int',
              'description' => 'Maximum inner blocks depth to include.'
            ],
            'limit' => [
              'type' => 'Int',
              'description' => 'Limit the number of top-level blocks returned'
            ]
          ],
          'resolve' => function ($root, $args, $context, $info) {
            $post = get_post($root->ID);
            BlockQL::$totalCalls++;
            $content = apply_filters('ed_blocks_pre_content_' . $post->post_type, $post->post_content, $post);
            $blocks = apply_filters('ed_early_content_blocks', null, $content, $root->ID, $args);
            if ($blocks) {
              return $blocks;
            }
            $blocks = $this->processBlocks(parse_blocks($content), $root->ID, $args);
            EDDynamicValues::resolveBlocks($blocks);
            if (@isset($post->post_type) && $post->post_type === 'wp_template_part' && is_array($blocks)) {
              foreach ($blocks as &$block) {
                $block['part'] = $root->post_name;
              }
            }
            return $blocks;
          }
        ]
      ]
    ]);

    register_graphql_interfaces_to_types(['WithContentBlocks'], ['ContentNode']);
  }

  public function registerBlockFields(Registry $registry) {
    // ACF also creates a registry when displaying field group settings.
    if (!doing_action('graphql_register_types')) return;

    // Several ACF groups can contribute to the same block or post meta field.
    $groups = [];
    foreach (acf_get_field_groups() as $group) {
      $targets = [];
      foreach ($group['location'] as $ruleset) {
        foreach ($ruleset as $rule) {
          if ($rule['operator'] !== '==' || $rule['param'] !== 'block') continue;
          $block = EDBlocks::getBlock($rule['value']);
          if (!$block) continue;

          $targets['CurrentBlock'][$block['graphqlFieldName']] = true;
          $meta = $block['postmeta'] ?? null;
          foreach ($meta['postTypes'] ?? [] as $postType) {
            $type = get_post_type_object($postType)->graphql_single_name ?? null;
            if ($type && !empty($meta['fieldName'])) {
              $targets[$type][$meta['fieldName']] = true;
            }
          }
        }
      }

      if (!$targets) continue;
      $fields = acf_get_fields($group) ?: [];
      foreach ($targets as $type => $names) {
        foreach (array_keys($names) as $name) {
          $groups[$type][$name] = array_merge($groups[$type][$name] ?? [], $fields);
        }
      }
    }

    foreach ($groups as $type => $fields) {
      foreach ($fields as $name => $subFields) {
        // ACF derives field names from type names. Bind them separately so
        // Event.info and Venue.info have distinct types and block IDs keep underscores.
        $group = [
          'key' => "group_ed_{$type}_{$name}",
          'graphql_field_name' => $type . '_' . $name,
          'sub_fields' => $subFields,
          'location' => [],
        ];
        $registry->register_acf_field_groups_to_graphql([$group]);
        register_graphql_field($type, $name, [
          'type' => $registry->get_field_group_graphql_type_name($group),
          'allowFieldUnderscores' => true,
          'isPreviewable' => true,
          'resolve' => static fn($node) => ['node' => $node, 'acf_field_group' => $group],
        ]);
      }
    }
  }

  public function getBlockProcessingRules() {
    $types = WP_Block_Type_Registry::get_instance()->get_all_registered();
    $rules = [];
    foreach ($types as $name => $type) {
      $rule = 'render';
      if ($name === 'core/column' || $name === 'core/columns') {
        $rule = 'layout';
      }
      $rules[$name] = $rule;
    }
    return $rules;
  }

  public function parseBlocks($content, $postID) {
    $blocks = $this->processBlocks(parse_blocks($content), $postID);
    EDDynamicValues::resolveBlocks($blocks);
    return $blocks;
  }

  public static function runBlockQuery($meta, $attributes, $postID) {
    // Determine if this is a 'post meta' block
    $isPostMetaBlock = isset($meta['use_post_meta']) && $meta['use_post_meta'];

    // Get the GraphQL parameters
    $params = EDTemplates::$queryParams ?? EDTemplates::getQueryParams();

    // Override the postId parameter when provided
    if ($postID) {
      $params['postId'] = $postID;
    }

    // ed_dump("Params for block \"" . $meta['id'] . "\": ", $params, $postID);

    // Load the query
    $query = new \ED\GraphQLQuery("blocks/" . $meta['id'], $params);

    if (!$query->exists()) return null;

    $willExecute = $query->prepare();
    if ($willExecute) {
      if (!isset($attributes['id'])) {
        $attributes['id'] = "block_" . acf_get_block_id($attributes, [], isset($meta['use_post_meta']));
      }
      BlockQLRoot::setContext($attributes);

      // For post meta blocks, setup additional context from ACF
      if ($isPostMetaBlock) {
        acf_add_block_meta_values($attributes, $postID);
      }
    }

    $result = $query->getResult();

    // Extract result data into props
    $props = [];
    if (!isset($result['data'])) {
      return null;
    }
    foreach ($result['data'] as $key => $value) {
      // Extract the block data
      if ($key === 'block') {
        foreach ($value as $blockKey => $result) {
          if ($blockKey !== $meta['graphqlFieldName']) {
            QueryMonitor::logNativeError("Invalid block name in block query for \"" . $meta['title'] . "\" - expected '" . $meta['graphqlFieldName'] . "' but found \"{$blockKey}\"");
          }
          $props = array_merge($props, $result ?? []);
        }
      } else {
        $props[$key] = $value;
      }
    }


    return $props;
  }

  public function isCoreLayoutBlock($block) {
    if ($block['blockName'] === 'core/column') return true;
    return false;
  }

  public function processSingleBlock($block, $postID) {
    // Add the className attribute as a property, using the default block style if one is set
    $block['class'] = isset($block['attrs']['className']) ? $block['attrs']['className'] : null;
    if (!isset($block['class']) && isset($meta['defaultBlockStyle'])) {
      $block['class'] = "is-style-" . $meta['defaultBlockStyle'];
    }

    if (strpos($block['blockName'], "acf/") === 0) {
      // ACF blocks should have their 
      $meta = EDBlocks::getBlock($block['blockName']);
      // $attrs = [
      //   'id' => $block['attrs']['id'],
      //   'data' => []
      // ];
      // foreach ($block['attrs']['data'] as $key => $val) {
      //   if (strpos($key, "_") === 0) {
      //     $attrs['data'][$val] = $block['attrs']['data'][substr($key, 1)];
      //     $attrs['data'][$key] = $val;
      //   }
      // }
      AssetManifest::importChunk("blocks/" . $meta['id'] . ".tsx", 'modulepreload');
      $block['props'] = $this->runBlockQuery($meta, $block['attrs'], $postID);
      if (isset($block['attrs']['inline'])) {
        $block['inline'] = $block['attrs']['inline'];
      }
      // Dynamic values are resolved all at once, after the whole block tree has been processed
      if (!empty($block['attrs']['values'])) {
        $block['values'] = $block['attrs']['values'];
      }

      $block['flags'] = @$meta['flags'];
      $block['tags'] = @$meta['tags'];
      $block['slug'] = @$meta['id'] ?? @$meta['acfName'];
      // if (TemplateParts::isPartBlock($block['blockName'])) {
      //   $partMeta = TemplateParts::getPartBlock($block['blockName']);
      //   $block['templatePart'] = $partMeta['title'];
      // }

      unset($block['attrs']);
      unset($block['innerContent']);
      unset($block['innerHTML']);
      return $block;
    } else {
      $rule = @$this->rules[$block['blockName']];
      if ($rule === 'render') {
        $block['innerHTML'] = apply_filters('the_content', render_block($block));
        unset($block['innerBlocks']);
        unset($block['innerContent']);
      } else if ($rule === 'layout') {
        unset($block['innerHTML']);
        unset($block['innerContent']);
      }
      $block['rule'] = $rule;
      return $block;
    }
  }

  public function processBlocks($blocks, $postID, $args = [
    'include' => null,
    'exclude' => null,
    'limit' => null,
    'maxDepth' => null,
    'flattenExcluded' => false,
    'includeHidden' => false,
  ]) {

    $args = [
      'include' => isset($args['include']) ? $args['include'] : null,
      'exclude' => isset($args['exclude']) ? $args['exclude'] : null,
      'limit' => isset($args['limit']) ? $args['limit'] : null,
      'maxDepth' => isset($args['maxDepth']) ? $args['maxDepth'] : null,
      'flattenExcluded' => isset($args['flattenExcluded']) ? $args['flattenExcluded'] : false,
      'includeHidden' => isset($args['includeHidden']) ? $args['includeHidden'] : false
    ];

    // Expand pattern blocks
    $expanded = [];
    foreach ($blocks as $block) {
      $metadata = isset($block['attrs']['metadata']) ? $block['attrs']['metadata'] : [];
      // Exclude 'hidden' blocks
      if (isset($metadata['blockVisibility']) && $metadata['blockVisibility'] === false) {
        continue;
      }
      if ($block['blockName'] === 'core/block') {
        $patternId = $block['attrs']['ref'];
        $post = get_post($patternId);
        if ($post) {
          $patternBlocks = apply_filters("ed_load_pattern_blocks", parse_blocks($post->post_content), $post, $postID, $args);
          foreach ($patternBlocks as $patternBlock) {
            $expanded[] = $patternBlock;
          }
        }
      } else if ($block['blockName'] === "core/slot-group") {
        if (isset($args['include']) && @count($args['include']) && $args['flattenExcluded'] && !in_array("core/slot-group", $args['include'])) {
          foreach ($block['innerBlocks'] ?? [] as $innerBlock) {
            $expanded[] = $innerBlock;
          }
          continue;
        }
        $expanded[] = [
          'blockName' => 'core/slot-group',
          'slotId' => @$block['attrs']['props']['id'],
          'innerBlocks' => $block['innerBlocks']
        ];
      } else {
        $expanded[] = $block;
      }
    }
    $blocks = $expanded;

    // Filter out empty blocks
    $blocks = array_filter($blocks, function ($block) {
      if ($block['blockName'] === "core/paragraph" && preg_match("/^\s*$/", strip_tags($block['innerHTML'], ["img"]))) {
        return false;
      }
      if (!$block['blockName'] && preg_match("/^\s*$/", $block['innerHTML'])) {
        // Empty block
        return false;
      } else {
        return true;
      }
    });

    $limit = (int)$args['limit'] > 0 ? (int)$args['limit'] : null;
    unset($args['limit']);

    // Process each block
    $input = $blocks;
    $blocks = [];
    foreach ($input as $block) {
      // Apply limit
      if ($limit > 0 && count($blocks) >= $limit) break;

      // Get block meta
      $meta = EDBlocks::getBlock($block['blockName'], true);

      $included = true;
      $childrenOnly = false;

      // Handle frontendMode property
      if ($meta && isset($meta['frontendMode'])) {
        if ($meta['frontendMode'] === 'hidden') {
          if ($args['flattenExcluded']) {
            $childrenOnly = true;
            $included = false;
          } else {
            continue;
          }
        } else if ($meta['frontendMode'] === 'childrenOnly') {
          $childrenOnly = true;
          $included = false;
        }
      }

      // Apply include/exclude filters
      if (is_array($args['include']) && count($args['include'])) {
        $matches = self::matchBlock($meta, $block, $args['include']);
        if (!$matches) {
          $included = false;
        }
      }
      if (is_array($args['exclude']) && count($args['exclude'])) {
        $matches = self::matchBlock($meta, $block, $args['exclude']);
        if ($matches) {
          $included = false;
        }
      }

      if ($args['flattenExcluded'] && !$included) {
        $childrenOnly = true;
      }

      if ($childrenOnly) {
        if (is_array(@$block['innerBlocks']) && count(@$block['innerBlocks'])) {
          $children = $this->processBlocks($block['innerBlocks'], $postID, [
            'include' => $args['include'],
            'exclude' => $args['exclude'],
            'limit' => $limit,
            'maxDepth' => $args['maxDepth'] - 1,
            'flattenExcluded' => $included ? false : $args['flattenExcluded'],
            'includeHidden' => $args['includeHidden']
          ]);
          foreach ($children as $block) {
            $blocks[] = $block;
          }
        }
        continue;
      }

      if ($included) {
        $block = $this->processSingleBlock($block, $postID);
        if (isset($block['innerBlocks']) && is_array($block['innerBlocks']) && count($block['innerBlocks'])) {
          $block['innerBlocks'] = $this->processBlocks($block['innerBlocks'], $postID, [
            'include' => $args['include'],
            'exclude' => $args['exclude'],
            'limit' => $limit,
            'maxDepth' => $args['maxDepth'] - 1,
            'includeHidden' => $args['includeHidden']
          ]);
        } else {
          unset($block['innerBlocks']);
        }
        $block = apply_filters("ed_process_single_block", $block);
        $blocks[] = $block;
      }
    }

    // Group blocks
    if (count(EDBlocks::$blockGroupTargets) > 0) {
      $blocks = $this->groupBlocks($blocks);
    }

    return $blocks;
  }

  public function matchBlock($meta, $block, $filter) {
    if (!is_array($filter)) {
      return true;
    }
    foreach ($filter as $cond) {
      // Match by ACF block name or ED block name
      if (strpos($cond, '*') !== false && function_exists('fnmatch')) {
        if (isset($meta['id']) && fnmatch($cond, $meta['id'])) {
          return true;
        }
        if (isset($meta['acfName']) && fnmatch($cond, $meta['acfName'])) {
          return true;
        }
      } else {
        if (isset($meta['id']) && $cond === $meta['id']) {
          return true;
        }
        if (isset($meta['acfName']) && $cond === $meta['acfName']) {
          return true;
        }
      }
      // Match by flag key/value
      if (isset($meta['flags']) && is_array($meta['flags'])) {
        if (preg_match("/^([^:=]+)=([^:=]+)$/", $cond, $matches)) {
          $key = $matches[1];
          $val = $matches[2];
          if (isset($meta['flags'][$key])) {
            $flagVal = $meta['flags'][$key];
            if ($flagVal == $val) {
              return true;
            }
          }
        }
      }
      // Match by tag
      if (isset($meta['tags']) && in_array($cond, $meta['tags'])) {
        return true;
      }
    }
    return false;
  }

  public function groupBlocks($blocks) {
    $grouper = new BlockGrouper();
    $result = $grouper->groupBlocks($blocks);;
    return $result;
  }
}

class BlockGrouper {
  private $result = [];

  private $currentTarget = null;
  private $currentGroupHTML = [];

  public function groupBlocks($blocks) {
    foreach ($blocks as $block) {
      $target = isset(EDBlocks::$blockGroupTargets[$block['blockName']]) ? EDBlocks::$blockGroupTargets[$block['blockName']] : null;
      if ($target !== $this->currentTarget) {
        if ($this->currentTarget) {
          $this->finalizeGroup();
        }
        if ($target) {
          $this->currentTarget = $target;
          $this->currentGroupHTML = [];
        }
      }
      if ($target) {
        $this->currentGroupHTML[] = $block['innerHTML'];
      } else {
        $this->result[] = $block;
      }
    }

    $this->finalizeGroup();

    return $this->result;
  }

  public function finalizeGroup() {
    if (!$this->currentTarget) return;

    $this->result[] = [
      'grouped' => true,
      'blockName' => $this->currentTarget,
      'innerHTML' => implode("\n", $this->currentGroupHTML),
      'props' => (object)[],
      'rule' => 'render'
    ];
    $this->currentTarget = null;
    $this->currentGroupHTML = [];
  }
}

class BlockQLRoot {

  public static $context = null;
  public $id = null;

  public static function setContext($context) {
    self::$context = $context;
  }

  public function __construct() {
    $this->id = self::$context['id'];
    acf_setup_meta(
      self::$context['data'] ?? [],
      self::$context['id'],
      false
    );
  }
}

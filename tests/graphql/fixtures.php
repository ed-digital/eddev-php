<?php

if (!isset($insert)) exit;

// Use high IDs to avoid objects already cached during WordPress startup.
$posts = range(900012, 900001);
$page = 900020;
$images = [900032, 900031];
$terms = [900042, 900041];
$inlineData = [
  'detail_author' => 'Sam', '_detail_author' => 'field_author',
  'rows' => 1, '_rows' => 'field_rows_author',
  'rows_0_author' => 'Kim', '_rows_0_author' => 'field_row_author',
];
$content = get_comment_delimited_block_content('acf/ed-smoke-inline', [
  'name' => 'acf/ed-smoke-inline', 'data' => $inlineData,
], '');
foreach (['post' => $posts, 'page' => [$page], 'attachment' => $images] as $type => $ids) {
  foreach ($ids as $id) {
    $insert($wpdb->posts, [
      'ID' => $id, 'post_type' => $type, 'post_title' => "Fixture $id", 'post_name' => "fixture-$id",
      'post_status' => $type === 'attachment' ? 'inherit' : 'publish',
      'post_mime_type' => $type === 'attachment' ? 'image/jpeg' : '',
      'post_date' => '2025-01-01 00:00:00', 'post_date_gmt' => '2025-01-01 00:00:00',
      'post_content' => $id === $page ? $content : '',
      'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '',
    ]);
  }
}
$insert($wpdb->postmeta, ['post_id' => $posts[0], 'meta_key' => '_thumbnail_id', 'meta_value' => $images[0]]);
foreach ($terms as $id) {
  $insert($wpdb->terms, ['term_id' => $id, 'name' => "Topic $id", 'slug' => "topic-$id"]);
  $insert($wpdb->term_taxonomy, ['term_id' => $id, 'taxonomy' => 'category', 'description' => '']);
}

// Register both block shapes before the first query builds the schema.
foreach (['meta', 'inline'] as $name) {
  EDBlocks::$blocks["acf/ed-smoke-$name"] = [
    'id' => "ed-smoke/$name",
    'title' => "Smoke $name",
    'acfName' => "acf/ed-smoke-$name",
    'graphqlFieldName' => "ed_smoke_$name",
    'use_post_meta' => $name === 'meta',
    'postmeta' => $name === 'meta' ? ['postTypes' => ['post'], 'fieldName' => 'edSmoke'] : null,
  ];
}
add_post_type_support('post', 'thumbnail');
ED()->registerEnumFieldType('ed_smoke_choice', [
  'type' => 'select',
  'options' => ['a' => 'Alpha', 'b' => 'Beta'],
]);

// Identically titled groups must still have distinct nested GraphQL types.
foreach (['meta' => 'speaker', 'inline' => 'author'] as $block => $label) {
  acf_add_local_field_group([
    'key' => "group_test_$label",
    'title' => 'Details',
    'show_in_graphql' => false,
    'location' => [[['param' => 'block', 'operator' => '==', 'value' => "acf/ed-smoke-$block"]]],
    'fields' => [
      ['key' => "field_detail_$label", 'name' => 'detail', 'type' => 'group', 'sub_fields' => [
        ['key' => "field_$label", 'name' => $label, 'type' => 'text'],
      ]],
      ['key' => "field_rows_$label", 'name' => 'rows', 'type' => 'repeater', 'sub_fields' => [
        ['key' => "field_row_$label", 'name' => $label, 'type' => 'text'],
      ]],
      ['key' => "field_sections_$label", 'name' => 'sections', 'type' => 'flexible_content', 'layouts' => [
        ['key' => "layout_entry_$label", 'name' => 'entry', 'label' => 'Entry', 'sub_fields' => [
          ['key' => "field_entry_$label", 'name' => $label, 'type' => 'text'],
        ]],
      ]],
      ['key' => "field_choice_$label", 'name' => 'choice', 'type' => 'ed_smoke_choice'],
    ],
  ]);
}

acf_add_local_field_group([
  'key' => 'group_reference_test',
  'title' => 'Reference test',
  'show_in_graphql' => false,
  'location' => [[['param' => 'block', 'operator' => '==', 'value' => 'acf/ed-smoke-inline']]],
  'fields' => [
    ['key' => 'field_pick', 'name' => 'pick', 'type' => 'post_object', 'post_type' => ['post']],
    ['key' => 'field_picks', 'name' => 'picks', 'type' => 'post_object', 'post_type' => ['post'], 'multiple' => 1],
    ['key' => 'field_related', 'name' => 'related', 'type' => 'relationship', 'post_type' => ['post', 'page']],
    ['key' => 'field_linked', 'name' => 'linked', 'type' => 'page_link', 'post_type' => []],
    ['key' => 'field_empty', 'name' => 'unselected', 'type' => 'image'],
    ['key' => 'field_photos', 'name' => 'photos', 'type' => 'gallery'],
    ['key' => 'field_cover', 'name' => 'cover', 'type' => 'image'],
    ['key' => 'field_download', 'name' => 'download', 'type' => 'file'],
    ['key' => 'field_private', 'name' => 'private_file', 'type' => 'file', 'graphql_capability' => 'do_not_allow'],
    ['key' => 'field_topic', 'name' => 'topic', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'radio'],
    ['key' => 'field_topics', 'name' => 'topics', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'checkbox'],
  ],
]);

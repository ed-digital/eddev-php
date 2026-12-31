<?php

if (!defined('WP_CLI') || !WP_CLI) exit;

$choice = acf_get_field('field_choice_speaker');
ob_start();
acf_render_field_wrap($choice);
$control = ob_get_clean();
if (!str_contains($control, '<select') || !str_contains($control, 'Alpha')) {
  $errors[] = 'The editor lost its select control or choices.';
}
$attrs = ['name' => 'acf/ed-smoke-meta', 'id' => 'block_meta'];
$values = [
  'detail_speaker' => 'Jo', '_detail_speaker' => 'field_speaker',
  'rows' => 1, '_rows' => 'field_rows_speaker',
  'rows_0_speaker' => 'Pat', '_rows_0_speaker' => 'field_row_speaker',
  'sections' => ['entry'], '_sections' => 'field_sections_speaker',
  'sections_0_speaker' => 'Lee', '_sections_0_speaker' => 'field_entry_speaker',
  'choice' => 'a', '_choice' => 'field_choice_speaker',
];
foreach ($values as $key => $value) {
  $insert($wpdb->postmeta, ['post_id' => $posts[0], 'meta_key' => $key, 'meta_value' => maybe_serialize($value)]);
}
$meta = EDBlocks::getBlock('acf/ed-smoke-meta');
$selection = 'detail { speaker } rows { speaker } sections { ... on EdGroupTestSpeakerSectionsEntryLayout { speaker } } choice';
$blockQuery = "block { ed_smoke_meta { $selection } }";
ED\QueryLoader::$cache['blocks/ed-smoke/meta.graphql'] = "query { $blockQuery }";
$actual = BlockQL::runBlockQuery($meta, $attrs, $posts[0]);
$expected = [
  'detail' => ['speaker' => 'Jo'],
  'rows' => [['speaker' => 'Pat']],
  'sections' => [['speaker' => 'Lee']],
  'choice' => 'a',
];
if ($actual !== $expected) $errors[] = 'Post meta: ' . wp_json_encode($actual);
$attrs['id'] = 'unprefixed';
$actual = BlockQL::runBlockQuery($meta, $attrs, $posts[0]);
if ($actual !== $expected) $errors[] = 'Unprefixed block ID: ' . wp_json_encode($actual);

ED\QueryLoader::$cache['blocks/ed-smoke/inline.graphql'] =
  'query { block { ed_smoke_inline { detail { author } rows { author } } } }';
$expectedInline = ['detail' => ['author' => 'Sam'], 'rows' => [['author' => 'Kim']]];
ED\QueryLoader::$cache['blocks/ed-smoke/meta.graphql'] = "query {
  page(id: $page, idType: DATABASE_ID) { contentBlocks(limit: 1) }
  post(id: $posts[0], idType: DATABASE_ID) { edSmoke { $selection } }
  $blockQuery
}";
$nested = BlockQL::runBlockQuery($meta, $attrs, $posts[0]);
if (($nested['page']['contentBlocks'][0]['props'] ?? null) !== $expectedInline) $errors[] = 'Missing nested inline props.';
if (($nested['post']['edSmoke'] ?? null) !== $expected) $errors[] = 'Missing post fields: ' . wp_json_encode($nested['post'] ?? null);
unset($nested['page'], $nested['post']);
if ($nested !== $expected) $errors[] = 'Outer block after nested query: ' . wp_json_encode($nested);
ED\QueryLoader::$cache['blocks/ed-smoke/meta.graphql'] = "query { $blockQuery }";

$values['choice'] = 'b';
$values['detail_speaker'] = 'Preview';
$expected['choice'] = 'b';
$expected['detail']['speaker'] = 'Preview';
$attrs['data'] = $values;
ob_start();
EDBlocks::renderBlockJSON($attrs);
$preview = json_decode(ob_get_clean(), true);
$expected['__clientId'] = $attrs['id'];
if ($preview !== $expected) $errors[] = 'Preview: ' . wp_json_encode($preview);

$block = EDBlocks::getBlock('acf/ed-smoke-inline');
$inline = BlockQL::runBlockQuery($block, ['name' => $block['acfName'], 'data' => $inlineData], 0);
if ($inline !== $expectedInline) {
  $errors[] = 'Inline: ' . wp_json_encode($inline);
}

<?php

if (!defined('WP_CLI') || !WP_CLI) exit;

// A databaseId query alone would also pass if codegen lost the concrete types.
$fields = WPGraphQL::get_schema()->getType('CurrentBlock')->getField('ed_smoke_inline')->getType();
foreach ([
  'pick' => 'Post', 'picks' => '[Post!]', 'linked' => 'ContentNode',
  'topic' => 'Category', 'topics' => '[Category!]',
  'cover' => 'MediaItem', 'download' => 'MediaItem', 'photos' => '[MediaItem!]',
] as $field => $expectedType) {
  $actualType = (string)$fields->getField($field)->getType();
  if ($actualType !== $expectedType) $errors[] = "$field: expected $expectedType, got $actualType";
}
$related = GraphQL\Type\Definition\Type::getNamedType($fields->getField('related')->getType());
$members = array_column($related->getTypes(), 'name');
sort($members);
if ($members !== ['Page', 'Post']) $errors[] = 'Unexpected relationship types: ' . wp_json_encode($members);

ED\QueryLoader::$cache['blocks/ed-smoke/inline.graphql'] = 'query {
  block {
    ed_smoke_inline {
      pick { databaseId }
      picks { databaseId }
      related { ... on ContentNode { databaseId } }
      linked { databaseId }
      unselected { databaseId }
      photos { databaseId }
      cover { databaseId }
      download { databaseId }
      privateFile { databaseId }
      topic { databaseId }
      topics { databaseId }
    }
  }
}';
$data = [
  'pick' => $posts[0],
  'picks' => [...$posts, $page, 999999999],
  'related' => [$page, $posts[1]],
  'linked' => $page,
  'photos' => $images,
  'cover' => $images[0],
  'download' => $images[1],
  'private_file' => $images[1],
  'topic' => $terms[0],
  'topics' => $terms,
];
ob_start();
EDBlocks::renderBlockJSON(['name' => 'acf/ed-smoke-inline', 'id' => 'block_references', 'data' => $data]);
$actual = json_decode(ob_get_clean(), true);
$node = static fn($id) => ['databaseId' => (int)$id];
$expected = [
  'pick' => $node($posts[0]),
  'picks' => array_map($node, $posts),
  'related' => [$node($page), $node($posts[1])],
  'linked' => $node($page),
  'unselected' => null,
  'photos' => array_map($node, $images),
  'cover' => $node($images[0]),
  'download' => $node($images[1]),
  'privateFile' => null,
  'topic' => $node($terms[0]),
  'topics' => array_map($node, $terms),
  '__clientId' => 'references',
];
if ($actual !== $expected) $errors[] = 'Unexpected references: ' . wp_json_encode($actual);

$result = graphql(['query' => '{ posts(first: 1, where: {orderby: {field: TITLE, order: DESC}}) {
  nodes { featuredImage { databaseId } }
  pageInfo { hasNextPage }
} }']);
$connection = $result['data']['posts'] ?? [];
if (($connection['nodes'] ?? []) !== [['featuredImage' => $node($images[0])]] || empty($connection['pageInfo']['hasNextPage'])) {
  $errors[] = 'Unexpected featured image or pagination: ' . wp_json_encode($connection);
}

// Only users who can edit this post should see preview changes.
$canPreview = current_user_can('edit_post', $posts[0]);
foreach ([$images[1], 0] as $previewId) {
  $result = graphql([
    'query' => "{ post(id: $posts[0], idType: DATABASE_ID) { featuredImage { databaseId } } }",
    'extensions' => ['preview' => ['databaseId' => $posts[0], 'featuredImageDatabaseId' => $previewId]],
  ]);
  $id = $canPreview ? $previewId : $images[0];
  if (($result['data']['post'] ?? null) !== ['featuredImage' => $id ? $node($id) : null]) {
    $errors[] = "Featured image preview $previewId: " . wp_json_encode($result['data'] ?? null);
  }
}

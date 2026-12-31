<?php

// wp eval-file vendor/ed-digital/eddev-php/tests/graphql-smoke.php --use-include --context=admin
if (!defined('WP_CLI') || !WP_CLI) exit;
if (!is_admin()) WP_CLI::error('Run with --context=admin to exercise editor field loading.');
if (!class_exists('EDGraphQLReferences') || !function_exists('acf_get_block_fields')) {
  WP_CLI::error('Activate an eddev-php v3 theme with ACF Pro.');
}
if (wp_using_ext_object_cache()) WP_CLI::error('Run on a local install without a persistent object cache.');
if (did_action('graphql_register_types')) WP_CLI::error('The GraphQL schema was built before the test fields could be registered.');

WP_CLI::log('WPGraphQL ' . WPGRAPHQL_VERSION . ', WPGraphQL for ACF ' . WPGRAPHQL_FOR_ACF_VERSION . ', ACF ' . ACF_VERSION);
$errors = [];
// GraphQLQuery strips errors from the returned props. Capture nested failures too.
add_action('graphql_return_response', static function ($response) use (&$errors) {
  foreach ($response['errors'] ?? [] as $error) {
    $errors[] = $error['message'] . ' ' . wp_json_encode($error['path'] ?? []);
  }
});

global $wpdb;
$original = [];
try {
  // Exercise real WP queries and loaders without inserting into the site's tables.
  // MySQL drops these tables when the CLI connection closes.
  foreach (['posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta'] as $table) {
    $original[$table] = $wpdb->$table;
    $temporary = "eddev_smoke_$table";
    if (false === $wpdb->query("CREATE TEMPORARY TABLE `$temporary` LIKE `{$wpdb->$table}`")) {
      throw new RuntimeException("Cannot create $temporary: $wpdb->last_error");
    }
    $wpdb->$table = $temporary;
  }

  $insert = static function ($table, $row) use ($wpdb) {
    if (!$wpdb->insert($table, $row)) throw new RuntimeException("Cannot seed $table: $wpdb->last_error");
  };
  require __DIR__ . '/graphql/fixtures.php';
  require __DIR__ . '/graphql/blocks.php';
  require __DIR__ . '/graphql/references.php';
} catch (Throwable $error) {
  $errors[] = $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine();
} finally {
  foreach ($original as $table => $name) $wpdb->$table = $name;
}

if ($errors) WP_CLI::error(implode("\n", $errors));
WP_CLI::success('GraphQL block metadata, editor previews, direct references, permissions and pagination passed.');

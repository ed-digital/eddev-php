# GraphQL compatibility checks

Run from an active eddev-php v3 theme after updating WPGraphQL or WPGraphQL
for ACF. Use a local WordPress install with ACF Pro, MySQL/MariaDB temporary
table privileges and no persistent object cache.

```sh
yarn -s wp eval-file vendor/ed-digital/eddev-php/tests/graphql-smoke.php --context=admin --use-include
```

Run again with `--user=<editor-id>` to test replacing and removing a featured
image in a preview. Without a user, the same requests must return the published
image. `--context=admin` loads the ACF editor controls; it doesn't log you in.
If using WP-CLI directly, replace `yarn -s wp` with `wp`.

The suite registers two blocks and local ACF fields for this process. It seeds
posts, attachments, terms and metadata in connection-local temporary tables.
No site content, generated queries or running JavaScript server are required.

The command prints the loaded plugin versions and exits non-zero on GraphQL
errors or unexpected schema types, block props, reference values, permissions
or pagination. Keep checks for specific site routes and integrations in the theme.

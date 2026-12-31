# Upgrading eddev-php from v2 to v3

v3 upgrades **WPGraphQL 1.32.1 → 2.31.0** and **WPGraphQL for ACF 0.5.3 → 3.3.0**.
The latter changes Composer name to `wp-graphql/wpgraphql-acf`. No eddev JS upgrade is required.

## 1. Update the theme’s `composer.json`

Set `"ed-digital/eddev-php": "v3.x-dev"` and remove both direct `wp-graphql/*`
requirements. v3 requires the plugins. Keep the eddev-php VCS repository and
append the entry below to `repositories` in the **theme**: Composer ignores
repositories defined by dependencies.

<details>
<summary>Copy this repository entry for the official release ZIPs</summary>

```json
{
  "type": "package",
  "package": [
    {
      "name": "wp-graphql/wp-graphql",
      "version": "2.31.0",
      "license": "GPL-3.0-or-later",
      "require": { "php": "^7.4 || ^8.0", "ext-mbstring": "*" },
      "dist": {
        "type": "zip",
        "url": "https://github.com/wp-graphql/wp-graphql/releases/download/wp-graphql/v2.31.0/wp-graphql.zip",
        "shasum": "a546fee187b3d59dfdb79aaa0004d1be19a6afc4"
      }
    },
    {
      "name": "wp-graphql/wpgraphql-acf",
      "version": "3.3.0",
      "license": "GPL-3.0-or-later",
      "require": { "wp-graphql/wp-graphql": "^2.31" },
      "dist": {
        "type": "zip",
        "url": "https://github.com/wp-graphql/wp-graphql/releases/download/wp-graphql-acf/v3.3.0/wp-graphql-acf.zip",
        "shasum": "cf237046df1526d9a37215fc81a3dd35f7406ad7"
      }
    }
  ]
}
```

</details>

Run `composer update ed-digital/eddev-php 'wp-graphql/*' -W` and commit `composer.lock`.

## 2. Update `functions.php`

Replace the old autoloader, plugin includes and boot call with the following.
Keep your existing `init` hook. Themes load after `plugins_loaded`, so start
the bundled ACF integration explicitly.

```php
require_once __DIR__ . '/vendor/autoload.php';
if (!defined('WPGRAPHQL_VERSION')) {
  require_once __DIR__ . '/vendor/wp-graphql/wp-graphql/wp-graphql.php';
}
if (!defined('WPGRAPHQL_FOR_ACF_VERSION')) {
  require_once __DIR__ . '/vendor/wp-graphql/wpgraphql-acf/wpgraphql-acf.php';
  if (did_action('plugins_loaded')) (new WPGraphQLAcf())->init();
}
\ED\Boot::boot();
```

## 3. Check queries and regenerate types

- Change `featuredImage { node { sourceUrl } }` to `featuredImage { sourceUrl }`
  and `featuredImage?.node?.sourceUrl` to `featuredImage?.sourceUrl`.
- Keep direct ACF media, post and taxonomy selections. Single picks return an
  object; multiple picks return an ordered list. Keep `nodes` on paginated
  collections such as `posts { nodes { title } }`.

Run `yarn dev --fast` to refresh the schema and TypeScript types, then run the
[GraphQL smoke tests](tests/README.md) and `yarn build`.

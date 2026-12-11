# Current Componenta dependency integration

This isolated Composer project installs the published callback packages together
on PHP 8.5.13 or newer. It resolves Interceptor 4, Serialize Interceptor 2,
CQRS Lock 4, CQRS Retry 4, HTTP Cache 2 and Policy 4 with the stable Componenta
dependency graph.

## Run the integration

Run these commands from the CQRS repository root.

```sh
composer validate --strict
composer update --working-dir=integration/latest-dependencies --no-interaction --prefer-dist
composer check-platform-reqs --working-dir=integration/latest-dependencies
php tests/consumer-smoke.php integration/latest-dependencies/vendor/autoload.php
```


The smoke test checks CQRS dispatch, configured services, immutable operation
metadata and result contracts using the consumer's production autoloader.
Each callback package covers its own behavior in its test suite. Keep the
consumer lock file when you need to repeat the resolution exactly.

## Historical source verification

The 2026-11-26 integration refresh used these published support commits. The
consumer lock file also records the CQRS checkout and all resolved released packages.

| Package | Verified source commit |
| --- | --- |
| DI | `e4f19ab9a9f6bd18da85fc52c8d478433a32baec` |
| Identity | `3feb94e0d64956ecdf7b22abed4a8bd9f597abeb` |
| Router | `8cc184cd44d14857511653e008cfc0a3ee8b0612` |
| Middleware Factory | `8eb058f32c7ba5939ba20095a5156cdee44d997b` |
| HTTP Responder | `6080a95ad9ebed4a659b8025df4ff0edb2d84add` |
| Pipeline | `1887909eee9aa0ad62d52afe90e686372862af47` |
| MIME Detector | `7bd035263f7ba96e351fbe5cbe3eda19ed7cc135` |

## Library manifests and CI

CQRS keeps its production requirements at `componenta/config ^4.0`,
`componenta/reflection ^3.0`, `componenta/di ^6.0`, and
`componenta/identity ^1.1.0`. Application roots opt into development versions;
the library does not lower global stability or publish root-only repositories.

The development CI lane checks out immutable DI and Identity commits and places
each checkout on its declared support branch locally before Composer inspects
the path repository. `.github/prepare-development-dependencies.php` modifies only
the disposable CI/consumer root. Release verification continues to install the
declared stable production requirements, so publishing is blocked until those
dependencies are released.

The support graph was verified on PHP 8.5.13 with each package's test suite and
with the Identity and CQRS production consumer checks. The initial Composer
resolution failed on the old Config 3, DI 5, and Reflection 2 constraints; the
compatibility branches resolve the real Config 4, DI 6, and Reflection 3 packages.
No production source adapters were necessary.

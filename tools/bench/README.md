# Benchmark scripts

Scripts that time the Jagua router. CI does not run them; run them by hand, always with Xdebug
off, and compare runs made on the same machine.

| Script | What it measures | Needs `ROUTER_BENCH_DIR` |
|---|---|---|
| `suites.php` | php-router-benchmark suites 4, 5, 6 and 8 (register, then dispatch), median of 20 runs | yes |
| `compete.php <router>` | suite 8 for Jagua and for `fastroute`, `jaunt`, `symfony-compiled`, `symfony-urlmatcher`: registration and dispatch timed apart | yes |
| `profile-dispatch.php` | suite 8: share of the dispatch time spent in the route lookup (`filterMatchingRoutes()`) | yes |
| `scale.php` | 10000 generated routes, 100 dispatches, in a random layout and with every route under `/[:lang]` | no |
| `matecat-timing.php` | the MateCat route table (`tests/fixtures/matecat/routes.json`): registration, then one dispatch per sample request (GET and POST, one POST with `X-HTTP-Method-Override`) | no |

```bash
export ROUTER_BENCH_DIR=/path/to/php-router-benchmark   # a checkout with vendor/ installed
php -d xdebug.mode=off tools/bench/suites.php
php -d xdebug.mode=off tools/bench/compete.php jagua
php -d xdebug.mode=off tools/bench/scale.php
```

- `ROUTER_BENCH_DIR` is a checkout of https://github.com/follestad/php-router-benchmark. Its
  data files feed the suites, and its `vendor/` provides the other routers. Only the classes of
  the other routers are loaded from there, never its copy of klein/klein.
- Jagua runs with its route index, `Matecat\Jagua\Routes\FilterRefineRouteIndex`.

## Updating the MateCat fixture

`tests/fixtures/matecat/routes.json` is generated from a MateCat checkout. It holds only the
route table (method, namespace, path, in registration order), no MateCat code:

```bash
MATECAT_DIR=/path/to/matecat php tools/export-matecat-routes.php
UPDATE_MATECAT_DUMP=1 ./vendor/bin/phpunit tests/Matecat/Tests/Jagua/MateCatRouteTableTest.php
git diff tests/fixtures/matecat/
```

Review the diff of `dispatch.expected.txt` before committing it: every line that changes is a
request that MateCat would route differently.

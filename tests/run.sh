#!/usr/bin/env bash
# Integration tests against a fake TMDb. Usage: tests/run.sh
set -u
cd "$(dirname "$0")/.."
rm -rf storage-test tests/fake-tmdb/hits
php -S 127.0.0.1:8792 -t tests/fake-tmdb tests/fake-tmdb/index.php >/dev/null 2>&1 & F=$!
WPMOLY_RELAY_CONFIG=tests/config.test.php php -S 127.0.0.1:8791 -t public public/index.php >/dev/null 2>&1 & R=$!
trap 'kill $F $R 2>/dev/null; rm -rf storage-test tests/fake-tmdb/hits' EXIT
sleep 0.5

FAIL=0
UA='WordPress/6.7.1; https://Example.org/blog/'
req() { curl -s -A "$UA" -H 'X-WPMoly-Version: 2.1.5' -o /tmp/relay-body.$$ -D /tmp/relay-head.$$ -w '%{http_code}' "http://127.0.0.1:8791$1"; }
check() { # name, url, expected status, python expression on body (b) and headers (h)
	local code; code=$(req "$2")
	if [ "$code" != "$3" ] || ! python3 -c "import json,sys; b=open('/tmp/relay-body.$$').read(); h=open('/tmp/relay-head.$$').read().lower(); j=json.loads(b) if b.startswith('{') else None; sys.exit(0 if ($4) else 1)"; then
		echo "FAIL $1 ($code) $(head -c 300 /tmp/relay-body.$$)"; FAIL=1
	else
		echo "ok   $1"
	fi
}

check 'home page'             '/'                                  200 "'TMDb relay' in b and 'content-security-policy' in h"
check 'privacy page'          '/privacy'                           200 "'Test Operator' in b and 'relay@example.org' in b"
check 'configuration'         '/api/configuration'                 200 "j['path']=='/3/configuration' and not j['query'] and j['bearer']=='Bearer test-token'"
check 'movie default lang'    '/api/movie/550'                     200 "j['path']=='/3/movie/550' and j['query']=={'language':'en'}"
check 'movie lang'            '/api/movie/550/fr/'                 200 "j['query']=={'language':'fr'}"
check 'movie imdb id'         '/api/movie/tt0137523/fr'            200 "j['path']=='/3/movie/tt0137523'"
check 'casts'                 '/api/movie/550/casts'               200 "j['path']=='/3/movie/550/casts' and not j['query']"
check 'releases'              '/api/movie/550/releases'            200 "j['path']=='/3/movie/550/releases'"
check 'images ignore lang'    '/api/movie/550/images/fr'           200 "j['path']=='/3/movie/550/images' and not j['query']"
check 'videos lang'           '/api/movie/550/videos/fr'           200 "j['path']=='/3/movie/550/videos' and j['query']=={'language':'fr'}"
check 'search'                '/api/search/movie/Fight%20Club/fr'  200 "j['path']=='/3/search/movie' and j['query']['query']=='Fight Club' and j['query']['language']=='fr' and j['query']['include_adult']=='false'"
check 'search slash title'    '/api/search/movie/AC%2FDC'          200 "j['query']['query']=='AC/DC' and j['query']['language']=='en'"
check 'search utf8'           '/api/search/movie/Am%C3%A9lie/fr'   200 "j['query']['query']=='Amélie'"
check 'cache hit'             '/api/movie/550'                     200 "'x-relay-cache: hit' in h and j['n']==1"
check 'cache miss header'     '/api/movie/551'                     200 "'x-relay-cache: miss' in h"
check 'upstream 404 passed'   '/api/movie/404'                     404 "j['status_code']==34"
check 'unknown legacy route'  '/api/person/1'                      404 "j['status_code']==34"
check 'bad movie id'          '/api/movie/abc'                     404 "True"
check 'bad lang'              '/api/movie/550/videos/<x>'          404 "True"
check 'v3 movie'              '/3/movie/550?language=fr&append_to_response=credits,evil,images&api_key=x&foo=1' 200 "j['path']=='/3/movie/550' and j['query']=={'append_to_response':'credits,images','language':'fr'} and 'access-control-allow-origin: *' in h"
check 'v3 search'             '/3/search/movie?query=alien&page=2' 200 "j['query']=={'page':'2','query':'alien'}"
check 'v3 find'               '/3/find/tt0137523?external_source=imdb_id' 200 "j['path']=='/3/find/tt0137523'"
check 'v3 not whitelisted'    '/3/account/1'                       404 "True"
check 'v3 traversal'          '/3/movie/..%2F..%2Faccount'         404 "True"
check 'post refused'          '/api/configuration' 200 "True"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST http://127.0.0.1:8791/api/configuration); [ "$code" = 405 ] && echo "ok   post refused (405)" || { echo "FAIL post ($code)"; FAIL=1; }
code=$(curl -s -o /dev/null -w '%{http_code}' -X OPTIONS http://127.0.0.1:8791/3/movie/550); [ "$code" = 204 ] && echo "ok   options preflight" || { echo "FAIL options ($code)"; FAIL=1; }

check 'stats needs token'     '/stats'                             404 "True"
check 'stats wrong token'     '/stats?token=nope'                  404 "True"
check 'stats json'            '/stats?token=secret-stats&format=json' 200 "j['sites_total']==1 and j['sites'][0]['host']=='example.org/blog' and j['sites'][0]['plugin_version']=='2.1.5' and j['sites'][0]['wp_version']=='6.7.1' and j['requests_30d']>=15"
check 'stats html escaped'    '/stats?token=secret-stats'          200 "'example.org/blog' in b and '<script' not in b"

# Rate limit: 40/minute in the test config, already used by the checks above
n=0; for i in $(seq 1 45); do c=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8791/api/configuration); [ "$c" = 429 ] && n=$((n+1)); done
[ $n -gt 0 ] && echo "ok   rate limited ($n x 429)" || { echo "FAIL rate limit"; FAIL=1; }

# No IP address in the database
if strings storage-test/relay.sqlite* 2>/dev/null | grep -q '127\.0\.0\.1'; then echo "FAIL ip stored"; FAIL=1; else echo "ok   no ip stored"; fi

# Cache files are compressed
f=$(find storage-test/cache -name '*.json.gz' | head -1)
if [ -n "$f" ] && gzip -t "$f" 2>/dev/null; then echo "ok   cache compressed"; else echo "FAIL cache compressed"; FAIL=1; fi

php tests/purge.php || FAIL=1

rm -f /tmp/relay-body.$$ /tmp/relay-head.$$
exit $FAIL

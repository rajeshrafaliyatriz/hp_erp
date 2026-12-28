# SearXNG for Market Signals

Market Signals can search with **Tavily** or **SearXNG**, chosen per organisation on *Market Signals → Advanced tools → AI & web search connectivity*
(administrators only). There is no automatic fallback between them: if the chosen one fails, the run fails and says why.

## Run a private instance

On the application server (Docker needed):

```bash
cd docs/searxng        # or copy this folder somewhere outside the web root
export SEARXNG_SECRET=$(openssl rand -hex 32)
docker compose up -d
curl -s "http://127.0.0.1:8888/search?q=school+tender&format=json" | head -c 400
```

The last command must print JSON with a `results` list. A `403` means `json` is missing from `search.formats` in `config/settings.yml`.

## Point the application at it

In the backend `.env`, then `php artisan config:clear` and restart the queue workers:

```ini
# The server's own instance. May be on localhost or a private network. Users never see this address.
SIGNALS_SEARXNG_URL=http://127.0.0.1:8888
# Only if a reverse proxy in front of it asks for a bearer token.
SIGNALS_SEARXNG_TOKEN=
# Internal "host:port" addresses that an organisation administrator may type in the app (comma separated). Empty = public addresses only.
SIGNALS_SEARXNG_ALLOWED_INTERNAL=
```

Then choose SearXNG on the connectivity screen (leave the base URL empty to use the server's), and press **Test connection**. It is only
"Connected" after that real request succeeds.

`SIGNALS_SEARCH_DRIVER=searxng` makes SearXNG the default for organisations that never chose.

## Engine quality

SearXNG is only as good as the engines behind it. Public engines rate-limit and block server addresses, so watch for them:

- `GET /stats` on the instance shows errors per engine. The app's test and run errors name engines that did not respond.
- Disable engines that keep failing, in `config/settings.yml` (`engines:` with `disabled: true`), or list the ones to use in the *Engines* box.
- Keep more than one general and more than one news engine enabled.
- Many engines ignore the time range or give no publication date. An undated result stays undated; the app never guesses one.

## Network safety

- Keep the port bound to `127.0.0.1` (or a private network). Do not publish the instance to the internet.
- An address typed in the app must resolve to a public address unless it is in `SIGNALS_SEARXNG_ALLOWED_INTERNAL`. Link-local and cloud
  metadata addresses are always refused, redirects are not followed, and answers over 2 MB are rejected.

## Compare with Tavily

```bash
php artisan signals:search-compare --tenant=<organisation id> --yes
```

It runs the fixed queries in `database/data/search_comparison_queries.json` through both providers with that organisation's settings and prints what
was measured. It makes real searches (Tavily credits are spent) and writes nothing to the database. Relevance is a word-match estimate; judge the
saved results (`--out=file.json`) by eye before drawing conclusions.

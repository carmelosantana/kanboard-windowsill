# Windowsill

A per-user weather card for the Kanboard dashboard, for a location each person picks for themselves:
current conditions, the next 24 hours, the next 7 days, air quality and an almanac of past years, over a
picture of today's weather.

## Features

- **Now:** a large icon, temperature, condition, feels like, and today's low–high bar with a marker at
  the current temperature.
- **Gauges:** rings for humidity, UV index and air quality (US AQI for US units, European AQI for metric),
  plus wind and the day's daylight from sunrise to sunset.
- **Hourly:** the next 24 hours from the location's current hour: time, icon, temperature and chance of
  precipitation.
- **7 days:** day, icon, chance of precipitation, low and high, with range bars on one shared scale for
  the week.
- **Almanac:** today's high and low next to the same date 1, 10, 50 and 100 years ago, and how much warmer
  or colder today's high is. Records start in 1940; earlier years say so. On 29 February a year without one
  uses 28 February.
- **Card art:** a picture for every kind of weather, by day and by night, in two styles, **Realistic** and
  **Toon**, or **None** for a plain card. Over art, the panels are frosted glass; without blur support, or
  with reduced transparency asked for, they are solid.
- Hourly, 7 days and Almanac are tabs; the card remembers the last one in your browser. Without
  JavaScript all three show.
- With [Harbor](https://github.com/carmelosantana/kanboard-harbor) 2.8.0 or later the card uses Harbor's
  tokens and progress slots; without it, the same layout falls back to Kanboard's colours.

## Setup

1. Open your profile and choose **Weather**, or use **Choose a place** on the dashboard card.
2. Search for a place by name. The places found are listed under the field, without leaving the page.
3. Choose **Use this place** on the right match. The widget appears on your dashboard.
4. Optionally change **Units** and **Card art** (Realistic, the default, Toon or None) and save.

A first place takes its country's units (US for the United States, metric elsewhere). Changing to another
place later keeps the units you chose. Without JavaScript every form still works; the page reloads instead.

Each user sets their own location; nobody else's dashboard shows it.

## Weather data

Forecasts, air quality and past weather come from [Open-Meteo](https://open-meteo.com/). Windowsill uses the Open-Meteo free tier,
which is for **non-commercial** use only and is limited to fewer than 10,000 calls per day. Data is
licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/); the widget shows the
required "Weather data by Open-Meteo.com" attribution. Commercial deployments need an Open-Meteo
commercial plan.

| Part | Open-Meteo API | Underlying data |
|---|---|---|
| Now, hourly, 7 days | Forecast | national weather services' models, combined by Open-Meteo |
| Air quality | Air Quality | CAMS, the Copernicus Atmosphere Monitoring Service |
| Almanac | Historical Weather | ERA5 reanalysis from the Copernicus Climate Change Service, from 1940 |

ERA5 is a reanalysis on a grid of about 25 km, so an almanac high or low is the grid cell's, not a
station reading, and can differ from a local weather station's record by a few degrees.

## Card art

The art is 29 scenes (clear, cloudy, fog, drizzle, rain, freezing rain, snow, showers, thunder, hail; day
and night where it matters) in each of two styles, 1200×500 WebP, about 1.9 MB in all. It was generated
for Windowsill with Z-Image Turbo on a local ComfyUI server. Every image's prompt, seed, model, steps,
size and SHA-256 is recorded in `Assets/art/manifest.json`; the scripts and prompts that made them are in
`tools/art/` in the repository (not in the release zip). Toon is an original bright, cel-shaded look; it
copies no game's art. The weather icons are original SVGs in `Assets/icons/`.

## Privacy

- Your coordinates are rounded to two decimal places (about 1 km) before they are stored or sent, to every
  Open-Meteo API alike.
- The Kanboard server fetches the forecast; your browser never contacts the weather provider.
- The text you type in place search is sent from the Kanboard server to Open-Meteo's geocoding API.
- Your location is stored in the Kanboard database, so whoever administers the server or database can
  read it. Kanboard admins do not see it in the user interface.
- The cached forecast and almanac sit in the `windowsill_cache` table, keyed by a hash of the rounded
  location and units, never the coordinates themselves. Removing your location, or deleting your user,
  deletes them.

## Trust

The server talks only to `api.open-meteo.com`, `geocoding-api.open-meteo.com`,
`air-quality-api.open-meteo.com` and `archive-api.open-meteo.com`, over HTTPS on port 443, through the plugin's own fetcher rather than Kanboard's HTTP client. It never follows a redirect
(any 3xx is a failure), gives up after 5 seconds, and stops reading a response past 64 KB. Kanboard's
proxy and certificate settings (`HTTP_PROXY_*`, `HTTP_VERIFY_SSL_CERTIFICATE`) still apply.

**For test stacks only:** when php-fpm's environment sets `WINDOWSILL_FIXTURE_URL` to a bare origin such as
`http://host.docker.internal:11998`, every one of those requests goes to that server instead, with the Open-Meteo
host as the first path segment (`/api.open-meteo.com/v1/forecast?…`). The plugin reads it from the server's
environment only, never from a request or a setting. A value that is more than an origin stops every request.
Leave it unset in production. The directory screenshots use it with `scripts/screenshots/fake-net.mjs`, so they
need no internet.

## Limits

Every search and forecast fetch shares the Kanboard server's Open-Meteo quota, which is counted per IP
address (600 calls a minute, 10,000 a day). To stay under it:

- each user gets at most 10 place searches a minute;
- each user gets at most 200 provider calls a day (searches and forecast fetches together), so one user
  can never spend more than 200 of the server's 8,000 daily calls;
- the whole server makes at most 300 provider calls a minute and 8,000 a day (searches and forecast
  fetches together);
- each user has one forecast refresh in flight at a time;
- each user's forecast fetches are at least 15 seconds apart, however often the location or units change.

A refresh spends one call on the forecast and, when it succeeds and budget is left, one on air quality.
The almanac is fetched once per local day (one call per year it can show, so three: the 100-year entry is
before the records start) and kept until the next day; a year that failed is retried at the next forecast
fetch. Air quality and almanac calls stop at the first refused budget and 15 seconds into a refresh: those
parts show "—" and the forecast still shows.

The counts are kept by the database, so parallel requests cannot slip past them. A held-back refresh shows
the cached forecast (or the card's outline while the first one loads) and the widget tries again up to
twice on that page load. When a daily or server-wide budget is spent, the widget shows the cached forecast
(or says weather is unavailable) and place search says, on the search field, that lookups are paused. An
invalid search query spends no budget.

### Ops note

The limits live in Kanboard's `settings` table as small `windowsill_*` rows per active user and per
window; a minute budget keeps its last hour of windows (up to 61 rows), a day budget the previous day, and
older windows are deleted as new ones start. Rows for deleted users are not
removed. On Postgres, two refreshes racing for the same user's lease log a duplicate-key error line; that is
expected. A budget row an admin edits into something that is not a count (non-numeric, or negative on MySQL)
refuses that budget until its window ends.

## Data for agents

The JSON-RPC method `getMyWeather` (no parameters) returns the signed-in user's card from the cache:
`state`, `label`, `units`, `art`, `fetched_at`, `forecast` and `almanac`. It never calls the weather
provider, never returns coordinates, and refuses the application token (it needs a user's own API
access). Parameters are refused. There are no write methods.

`refreshMyWeather` answers the same, but first fetches the forecast when it is due. The dashboard's limits
apply: a forecast younger than 30 minutes is never fetched again, and a failure waits 10 minutes. It is for
apps such as Beige Code and is not an MCP tool.

`mcp-tools.json` describes it to McpServer as the read-only tool `windowsill_weather` (action `read`).
McpServer offers plugin tools only to tokens with the full profile and write scope; a read-only token does
not see it.

## Requirements

- Kanboard 1.2.47 or later, PHP 8.4 or later.
- No dependencies: no other plugins, no Composer or npm packages, no build step.
- Recommended: Harbor 2.8.0 or later.

## License

MIT — see [LICENSE](LICENSE).

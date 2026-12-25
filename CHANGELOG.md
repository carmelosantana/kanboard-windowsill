# Changelog

## 0.5.0 — 2026-12-25

- Apps can show the weather too: the JSON-RPC method `refreshMyWeather` returns the same card as `getMyWeather`
  and first fetches the forecast when it is due, under the same limits as the dashboard.
- Windowsill announces itself to Beige Code through ModMenu 1.14 (`beige:addons`). Nothing changes without it.
- Two refreshes at the same moment no longer fetch the forecast twice, or again right after a failure.

## 0.4.0 — 2026-12-19

- The dashboard card is rebuilt on Harbor 2.8 tokens and progress slots, with Kanboard colour fallbacks:
  a header with today's weather art, frosted-glass panels over the art, and solid panels when blur or
  transparency is unavailable or reduced.
- Rings for humidity, UV index and air quality; bars for wind, daylight and today's low–high range.
- Hourly forecast for the next 24 hours and a 7-day forecast with range bars on one shared scale.
- Air quality from Open-Meteo (CAMS): US AQI with US units, European AQI with metric.
- Almanac: today against the same date 1, 10, 50 and 100 years ago, from ERA5 records back to 1940.
- Card art in two styles, Realistic and Toon, for 29 kinds of weather by day and night, or None; chosen
  per user under Profile → Weather → Card art. New SVG weather icons.
- Hourly, 7 days and Almanac are keyboard-accessible tabs that remember the last one picked.
- Weather settings: place search lists what it found under the field without leaving the page, and says
  what is wrong on the field itself, keeping what you typed. One button per place; a first place takes its
  country's units and a later one keeps the units you chose. Card art is a choice of pictures. Buttons show
  when they are working and cannot be sent twice. Every form still works without JavaScript.
- The card invites you to choose a place when none is set, shows its own outline while the first forecast
  loads, lets the hourly strip be scrolled from the keyboard and says how long the day is.
- The forecast and almanac are cached in a new `windowsill_cache` table (deleted with the user) instead of
  user metadata; the old metadata cache row is removed.
- New JSON-RPC method `getMyWeather` and `mcp-tools.json` for agents: read-only, cache-only, no coordinates.
- The fetcher also allows `air-quality-api.open-meteo.com` and `archive-api.open-meteo.com`.
- Test stacks can send every Open-Meteo request to one local server with `WINDOWSILL_FIXTURE_URL`, read from
  php-fpm's environment only. Unset, nothing changes. The directory screenshots use it so they need no internet.

## 0.3.2 — 2026-12-11

- The dashboard widget header is no longer drawn as a bar; quieter buttons and theme radii.

## 0.3.1 — 2026-12-03

- Security: weather requests no longer go through a proxy taken from the server's environment
  (`https_proxy`, `all_proxy`). Only the proxy an admin sets in Kanboard's `HTTP_PROXY_*` settings is used;
  with none set, requests go direct.

## 0.3.0 — 2026-12-01

- Use Harbor's settings kit for the profile Weather page and place search results.

## 0.2.0 — 2026-11-30

- Theme the dashboard weather widget with Harbor 2.3.0 tokens and retain Kanboard theme fallbacks.
- Load Windowsill CSS and JavaScript only on the dashboard overview and Windowsill routes.

## 0.1.0 — 2026-11-23

- Dashboard widget with current conditions and a three-day forecast, shown only on your own dashboard.
- Weather page in your profile: search for a place, pick a match, choose US or metric units, or remove
  your location.
- Forecasts and place search come from Open-Meteo, fetched by the server, with the required attribution;
  the free tier is for non-commercial use.
- Forecasts are cached for 30 minutes; an older forecast is shown (marked "as of") for up to 24 hours
  while the provider is down, and a failed fetch is not retried for 10 minutes.
- The widget refreshes itself from the Kanboard server (same origin, CSRF-protected); the browser never
  contacts the weather provider.
- The server fetches only from the two Open-Meteo hosts over HTTPS, never follows a redirect, and
  bounds each request to 5 seconds and 64 KB.
- Per-user request limits: 10 place searches a minute, one forecast refresh in flight, and forecast
  fetches at least 15 seconds apart; removing a location or switching units does not reset them.
- Request budgets are counted atomically by the database, so parallel requests cannot pass them, and the
  server as a whole makes at most 300 Open-Meteo calls a minute and 8,000 a day.
- Each user makes at most 200 Open-Meteo calls a day, searches and forecasts together; an invalid search
  query spends no budget.
- Privacy: coordinates are rounded to about 1 km before they are stored or sent, and coordinates and
  place queries are never written to Kanboard's logs.

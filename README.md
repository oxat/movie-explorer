# 🎬 Movie Explorer — IMDb Scraper (No API Key)

> A powerful PHP single-file application that lets you search movies & TV series, browse IMDb charts, view full cast & crew details, watch trailers, and generate complete SEO data — all without an API key or account.

---

## ✨ Features

- 🔍 **Smart Search** — Search movies, TV series, and actors using IMDb's live suggestion API with autocomplete
- 🔥 **Top Popular** — Browse IMDb's most popular movies in real-time (MovieMeter chart)
- 🏆 **Top 250 Movies & Series** — Full IMDb Top 250 lists for both films and TV shows
- 🎭 **Full Movie Details** — Rating, votes, genres, directors, cast, runtime, certificate, release date, budget, box office, awards
- 👤 **Actor / Person Pages** — Biography, filmography, known-for titles, photos
- 📺 **TV Series Support** — Season tabs, episode list with ratings and descriptions
- 🎬 **YouTube Trailers** — Embedded trailer search directly on the movie page
- 🖼️ **Photo Gallery + Lightbox** — Full-screen photo viewer with keyboard navigation
- 🤖 **SEO Generator** — Generates complete SEO packages per movie/actor in EN & RO:
  - Meta Title, Meta Description, Keywords
  - Open Graph tags (Facebook/LinkedIn)
  - Twitter Card tags
  - Canonical URL & SEO slug
  - Schema.org JSON-LD structured data
  - Ready-to-paste HTML `<head>` tags
- ⚡ **JSON API Mode** — Raw JSON endpoint for any movie or actor (downloadable)
- 📋 **Copy & Export** — Copy individual fields or export full SEO data as `.json`
- 🌙 **Dark UI** — Clean, responsive dark-mode interface

---

## 🛠️ How It Works

This project uses **three layers of data extraction** from IMDb, in order of reliability:

1. **IMDb Suggestion API** (`v3.sg.media-imdb.com`) — The same endpoint used by IMDb's own search bar. Fast, no auth required.
2. **Next.js embedded JSON** (`__NEXT_DATA__`) — Parsed from IMDb page source for structured data.
3. **HTML scraping fallback** — Raw regex parsing as a last resort when the above fail.

All requests are made server-side via PHP cURL, so there are no CORS issues and no API keys needed.

---

## 🚀 Installation

### Requirements
- PHP **7.4** or higher
- PHP **cURL** extension enabled
- A web server: Apache or Nginx

### Steps

**1. Clone the repository**
```bash
git clone https://github.com/oxat/movie-explorer.git
cd movie-explorer
```

**2. Upload to your server**

Copy `movie.php` to your web server's public directory (e.g. `/var/www/html/` or your hosting's `public_html`).

**3. Open in browser**
```
https://yourdomain.com/movie.php
```

That's it. No database, no `.env`, no dependencies.

---

## 📡 API / JSON Endpoints

The app exposes a simple JSON API you can use in other projects:

| Endpoint | Description |
|---|---|
| `movie.php?mode=json&id=tt0111161` | Full movie data as JSON |
| `movie.php?mode=json&id=nm0000093` | Full actor data as JSON |
| `movie.php?mode=json&id=tt0111161&download=1` | Download JSON file |
| `movie.php?mode=json_search&q=inception` | Search results as JSON |
| `movie.php?mode=poster&id=tt0111161` | Poster image proxy (avoids CORS) |

---

## 🗂️ Project Structure

```
movie.php       ← Entire application (single file: PHP + HTML + CSS + JS)
README.md       ← This file
```

Everything is contained in one self-sufficient PHP file — no frameworks, no npm, no build step.

---

## ⚙️ Configuration

At the top of `movie.php` you can adjust:

```php
$userAgent = 'Mozilla/5.0 ...';   // User-agent string for cURL requests
```

Timeouts and request headers are configurable inside the `fetchUrl()` and `fetchJsonUrl()` functions.

---

## ⚠️ Disclaimer

This project scrapes publicly available data from IMDb for **personal and educational use only**. It does not store, redistribute, or commercialize any IMDb data. Always respect [IMDb's Terms of Service](https://www.imdb.com/conditions).

---

## 📄 License

MIT License — free to use, modify, and distribute.

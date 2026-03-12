<?php
/**
 * Movie Explorer - IMDb (fara API key)
 * Cauta filme si seriale, top populare, detalii complete
 */

error_reporting(0);
$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36';

// ─── HELPERS ──────────────────────────────────────────────────────────────────
function fetchUrl($url, $ua, $referer = '') {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_REFERER        => $referer ?: 'https://www.imdb.com/',
        CURLOPT_HTTPHEADER     => [
            'Accept-Language: en-US,en;q=0.9',
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ],
    ]);
    $data = curl_exec($ch);
    curl_close($ch);
    return $data ?: '';
}

function fetchJsonUrl($url, $ua) {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/javascript, */*',
            'Origin: https://www.imdb.com',
            'Referer: https://www.imdb.com/',
        ],
    ]);
    $data = curl_exec($ch);
    curl_close($ch);
    return json_decode($data ?: '', true);
}

function extractMeta($html, $prop) {
    foreach ([
        '/<meta[^>]+(?:property|name)=["\']' . preg_quote($prop, '/') . '["\'][^>]+content=["\']([^"\']+)["\'][^>]*>/i',
        '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']' . preg_quote($prop, '/') . '["\'][^>]*>/i',
    ] as $pattern) {
        if (preg_match($pattern, $html, $m)) return htmlspecialchars_decode($m[1]);
    }
    return null;
}

function extractLdJson($html) {
    if (preg_match('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/si', $html, $m))
        return json_decode(trim($m[1]), true);
    return null;
}

function extractNextData($html) {
    if (preg_match('/<script[^>]+id=["\']__NEXT_DATA__["\'][^>]*>(.*?)<\/script>/si', $html, $m))
        return json_decode(trim($m[1]), true);
    return null;
}

function clean($t) {
    return trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($t ?? '', ENT_QUOTES, 'UTF-8'))));
}

function resizeImg($url, $size = 'SX300') {
    if (!$url) return '';
    // Inlocuieste dimensiunea existenta sau adauga una noua
    $url = preg_replace('/\._V1_[^\.]+\.(jpg|png|jpeg)/i', '._V1_' . $size . '.$1', $url);
    return $url;
}

// ─── SEARCH cu IMDb Suggestion API (stabil, fara autentificare) ───────────────
function searchMovies($query, $ua) {
    $results = [];

    // METODA 1: IMDb Suggestion API - returneaza JSON instant
    // Acesta este endpoint-ul pe care il foloseste bara de cautare a IMDb
    $suggestUrl = 'https://v3.sg.media-imdb.com/suggestion/x/' . rawurlencode($query) . '.json';
    $data = fetchJsonUrl($suggestUrl, $ua);

    if (!empty($data['d'])) {
        foreach ($data['d'] as $item) {
            $id = $item['id'] ?? '';
            if (!$id) continue;
            $prefix = substr($id, 0, 2);
            // Acceptam tt (titluri) SI nm (persoane/actori)
            if ($prefix !== 'tt' && $prefix !== 'nm') continue;
            $title = $item['l'] ?? '';
            $year  = '';
            if (isset($item['y']))  $year = (string)$item['y'];
            elseif (isset($item['yr'])) $year = $item['yr'];
            $type  = $item['q'] ?? '';
            $image = '';
            if (!empty($item['i']['imageUrl'])) {
                $image = resizeImg($item['i']['imageUrl'], 'SX200');
            }
            // Pentru persoane adaugam rolul din descriere
            $description = '';
            if ($prefix === 'nm') {
                $type = 'Persoană';
                if (!empty($item['s'])) $description = $item['s']; // ex: "Actor, Game of Thrones"
            }
            if ($title) {
                $results[] = [
                    'id'          => $id,
                    'title'       => $title,
                    'year'        => $year,
                    'type'        => $type,
                    'image'       => $image,
                    'description' => $description,
                    'isPerson'    => ($prefix === 'nm'),
                ];
            }
            if (count($results) >= 15) break;
        }
    }

    // METODA 2: IMDb Find page cu Next.js data
    if (empty($results)) {
        $html = fetchUrl('https://www.imdb.com/find/?q=' . urlencode($query) . '&s=tt', $ua);
        $next = extractNextData($html);
        if ($next) {
            // Diferite structuri posibile in functie de versiunea IMDb
            $titles = [];
            $titlesA = $next['props']['pageProps']['titleResults']['results'] ?? [];
            $titlesB = $next['props']['pageProps']['findPageMeta']['titleResults']['results'] ?? [];
            $titles  = !empty($titlesA) ? $titlesA : $titlesB;

            // Uneori sunt in sections
            if (empty($titles)) {
                $secs = $next['props']['pageProps']['titleResults']['sections'] ?? [];
                foreach ($secs as $sec) {
                    foreach (($sec['items'] ?? []) as $it) $titles[] = $it;
                }
            }

            foreach (array_slice($titles, 0, 12) as $item) {
                $id    = $item['id'] ?? $item['titleId'] ?? '';
                $title = $item['titleNameText'] ?? $item['originalTitleText'] ?? '';
                $year  = $item['titleReleaseText'] ?? '';
                $type  = $item['titleTypeText'] ?? '';
                $image = resizeImg($item['titlePosterImageModel']['url'] ?? $item['primaryImage']['url'] ?? '', 'SX200');
                if ($id && $title) {
                    $results[] = ['id' => $id, 'title' => $title, 'year' => $year, 'type' => $type, 'image' => $image];
                }
            }
        }

        // METODA 3: Scraping HTML brut ca ultim fallback
        if (empty($results)) {
            preg_match_all('/href="\/title\/(tt\d+)\/?[^"]*"[^>]*>\s*(?:<[^>]+>\s*)*([^<]{2,80})</u', $html, $m, PREG_SET_ORDER);
            $seen = [];
            foreach ($m as $row) {
                $t = clean($row[2]);
                if (!isset($seen[$row[1]]) && strlen($t) > 1) {
                    $seen[$row[1]] = true;
                    $results[] = ['id' => $row[1], 'title' => $t, 'year' => '', 'type' => '', 'image' => ''];
                }
                if (count($results) >= 12) break;
            }
        }
    }

    return $results;
}

// ─── TOP POPULAR ──────────────────────────────────────────────────────────────
function getTopPopular($ua) {
    $results = [];
    $html = fetchUrl('https://www.imdb.com/chart/moviemeter/', $ua);

    // METODA 1: Next.js JSON embedded in pagina
    $next = extractNextData($html);
    if ($next) {
        // Cauta edges in locatii diferite (IMDb schimba structura periodic)
        $edges = null;
        $possiblePaths = [
            ['props','pageProps','pageData','chartTitles','edges'],
            ['props','pageProps','pageData','chartTitles','items'],
            ['props','pageProps','chartTitles','edges'],
            ['props','pageProps','chartTitles','items'],
        ];
        foreach ($possiblePaths as $path) {
            $node = $next;
            foreach ($path as $k) { $node = $node[$k] ?? null; if ($node === null) break; }
            if (!empty($node)) { $edges = $node; break; }
        }

        if ($edges) {
            foreach ($edges as $i => $edge) {
                $node   = isset($edge['node']) ? $edge['node'] : $edge;
                $id     = $node['id'] ?? '';
                $title  = $node['titleText']['text'] ?? $node['title'] ?? '';
                $year   = $node['releaseYear']['year'] ?? '';
                $rating = $node['ratingsSummary']['aggregateRating'] ?? '';
                $image  = resizeImg($node['primaryImage']['url'] ?? '', 'SX200');
                $rank   = $node['meterRanking']['currentRank'] ?? ($i + 1);
                if ($id && $title) {
                    $results[] = compact('id','title','year','rating','image','rank');
                }
            }
        }
    }

    // METODA 2: Regex pe JSON-ul embedded in HTML
    if (empty($results)) {
        preg_match_all('/"id":"(tt\d+)"[^}]{0,400}"titleText":\{"text":"([^"]+)"/', $html, $m, PREG_SET_ORDER);
        $seen = [];
        foreach (array_slice($m, 0, 25) as $i => $row) {
            if (!isset($seen[$row[1]])) {
                $seen[$row[1]] = true;
                $results[] = ['id' => $row[1], 'title' => clean($row[2]), 'year' => '', 'rating' => '', 'image' => '', 'rank' => $i+1];
            }
        }
    }

    return $results;
}

// ── Top 250 Filme ─────────────────────────────────────────────────────────
function getTop250Movies($ua) {
    return _parseTop250('https://www.imdb.com/chart/top/', $ua);
}

// ── Top 250 Seriale ───────────────────────────────────────────────────────
function getTop250Series($ua) {
    return _parseTop250('https://www.imdb.com/chart/toptv/', $ua);
}

function _parseTop250($url, $ua) {
    $results  = [];
    $isSeries = strpos($url, 'toptv') !== false;
    $html     = fetchUrl($url, $ua);

    // METODA 1: Next.js JSON embedded in pagina (aceeasi structura ca Top Populare)
    $next = extractNextData($html);
    if ($next) {
        $edges = null;
        $possiblePaths = [
            ['props','pageProps','pageData','chartTitles','edges'],
            ['props','pageProps','pageData','chartTitles','items'],
            ['props','pageProps','chartTitles','edges'],
            ['props','pageProps','chartTitles','items'],
        ];
        foreach ($possiblePaths as $path) {
            $node = $next;
            foreach ($path as $k) { $node = $node[$k] ?? null; if ($node === null) break; }
            if (!empty($node)) { $edges = $node; break; }
        }
        if ($edges) {
            foreach ($edges as $i => $edge) {
                $node   = isset($edge['node']) ? $edge['node'] : $edge;
                $id     = $node['id'] ?? '';
                $title  = $node['titleText']['text'] ?? $node['title'] ?? '';
                $year   = $node['releaseYear']['year'] ?? '';
                $rating = $node['ratingsSummary']['aggregateRating'] ?? '';
                $image  = resizeImg($node['primaryImage']['url'] ?? '', 'SX200');
                $rank   = $node['chartRanking']['currentRank']
                       ?? $node['meterRanking']['currentRank']
                       ?? ($i + 1);
                if ($id && $title) {
                    $results[] = compact('id','title','year','rating','image','rank');
                }
            }
        }
    }

    // METODA 2: Regex pe __NEXT_DATA__ / JSON embedded (fallback structura diferita)
    if (empty($results)) {
        // Cauta direct in HTML lista de titluri cu id tt...
        preg_match_all('/"id":"(tt\d+)"[^}]{0,500}?"titleText":\{"text":"([^"]+)"/', $html, $m, PREG_SET_ORDER);
        $seen = [];
        foreach ($m as $i => $row) {
            if (isset($seen[$row[1]])) continue;
            $seen[$row[1]] = true;
            // Incearca sa extraga rating si rank din context
            $ctx    = substr($html, max(0, strpos($html, $row[1]) - 200), 600);
            $rating = '';
            $rank   = $i + 1;
            if (preg_match('/"aggregateRating":([\d.]+)/', $ctx, $rm)) $rating = $rm[1];
            if (preg_match('/"currentRank":(\d+)/', $ctx, $rkm))       $rank   = (int)$rkm[1];
            $results[] = ['id'=>$row[1],'title'=>clean($row[2]),'year'=>'','rating'=>$rating,'image'=>'','rank'=>$rank];
        }
    }

    // METODA 3: Wikidata SPARQL (ultimul resort — fara imagini/rating dar stabil)
    if (empty($results)) {
        $wdList   = $isSeries ? 'wd:Q1046088' : 'wd:Q83193';
        $yearProp = $isSeries ? 'wdt:P580'    : 'wdt:P577';
        $sparql   = 'SELECT ?imdb ?titleLabel ?year WHERE {
  ?item wdt:P345 ?imdb.
  ?item p:P444 ?stmt.
  ?stmt pq:P459 ' . $wdList . '.
  OPTIONAL { ?item ' . $yearProp . ' ?d. BIND(YEAR(?d) AS ?year) }
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en". }
  FILTER(STRSTARTS(?imdb,"tt"))
} LIMIT 260';
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => 'https://query.wikidata.org/sparql?query=' . urlencode($sparql) . '&format=json',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/sparql-results+json',
                'User-Agent: MovieExplorer/1.0',
            ],
        ]);
        $raw = curl_exec($ch); curl_close($ch);
        if ($raw) {
            $seen = [];
            foreach (json_decode($raw, true)['results']['bindings'] ?? [] as $i => $row) {
                $id    = $row['imdb']['value']       ?? '';
                $title = $row['titleLabel']['value'] ?? '';
                $year  = $row['year']['value']        ?? '';
                if (!$id || !$title || isset($seen[$id])) continue;
                $seen[$id] = true;
                $results[] = ['id'=>$id,'title'=>$title,'year'=>$year,'rating'=>'','image'=>'','rank'=>$i+1];
            }
        }
    }

    if ($results) {
        usort($results, function($a,$b){ return $a['rank'] - $b['rank']; });
    }
    return $results;
}

function getMovieDetails($imdbId, $ua) {
    $url  = "https://www.imdb.com/title/{$imdbId}/";
    $html = fetchUrl($url, $ua);

    $movie = [
        'id' => $imdbId, 'url' => $url,
        'title' => '', 'year' => '', 'rating' => '', 'votes' => '',
        'duration' => '', 'genres' => [], 'interests' => [],
        'description' => '', 'poster' => '', 'trailer' => '', 'trailerId' => '',
        'directors' => [], 'writers' => [], 'creators' => [], 'stars' => [],
        'cast' => [], 'countries' => [], 'languages' => [],
        'budget' => '', 'gross' => '', 'releaseDate' => '',
        'awards' => '', 'keywords' => [], 'type' => '', 'certificate' => '',
        'photos' => [],
        'seasons' => [],
        'episodes' => [],
        'ytTrailerId' => '',   // YouTube trailer videoId (fallback)
    ];

    // ══════════════════════════════════════════════════════════════════════════
    // PASUL 1: JSON-LD — date de baza (stabil, rapid)
    // ══════════════════════════════════════════════════════════════════════════
    $ld = extractLdJson($html);
    if ($ld) {
        $movie['title']       = $ld['name'] ?? '';
        $movie['description'] = $ld['description'] ?? '';
        $movie['poster']      = $ld['image'] ?? '';
        $movie['rating']      = (string)($ld['aggregateRating']['ratingValue'] ?? '');
        $movie['votes']       = (string)($ld['aggregateRating']['ratingCount'] ?? '');
        $movie['type']        = $ld['@type'] ?? '';
        $movie['releaseDate'] = $ld['datePublished'] ?? '';
        if (!$movie['year'] && $movie['releaseDate']) $movie['year'] = substr($movie['releaseDate'], 0, 4);
        if (isset($ld['duration'])) {
            $movie['duration'] = trim(str_replace(['PT','H','M'], ['','h ','m'], $ld['duration']));
        }
        // Genuri de baza din JSON-LD
        if (isset($ld['genre'])) {
            $movie['genres'] = is_array($ld['genre']) ? $ld['genre'] : [$ld['genre']];
        }
        // Regizori
        if (isset($ld['director'])) {
            $dirs = is_array($ld['director']) ? $ld['director'] : [$ld['director']];
            foreach ($dirs as $d) if (!empty($d['name'])) $movie['directors'][] = $d['name'];
        }
        // Scenaristi / Creatori
        if (isset($ld['creator'])) {
            $crs = is_array($ld['creator']) ? $ld['creator'] : [$ld['creator']];
            foreach ($crs as $c) {
                if (($c['@type'] ?? '') === 'Person' && !empty($c['name'])) {
                    $movie['writers'][] = $c['name'];
                }
            }
        }
        // Actori de baza din JSON-LD (fara poze inca)
        if (isset($ld['actor'])) {
            $actors = is_array($ld['actor']) ? $ld['actor'] : [$ld['actor']];
            foreach (array_slice($actors, 0, 20) as $a) {
                if (!empty($a['name'])) $movie['cast'][] = ['name' => $a['name'], 'image' => '', 'character' => ''];
            }
        }
        // Keywords
        if (isset($ld['keywords'])) {
            $movie['keywords'] = array_slice(array_filter(array_map('trim', explode(',', $ld['keywords']))), 0, 12);
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // PASUL 2: HTML Scraping direct — genuri extinse, cast cu roluri si poze,
    //          trailer, creatori, tara, limba
    // ══════════════════════════════════════════════════════════════════════════

    // ── Interese / Genuri extinse (ipc-chip__text) ────────────────────────────
    // Ex: Fantasy Epic, Political Drama, Sword & Sorcery, Action, Adventure...
    preg_match_all('/<span class="ipc-chip__text">([^<]+)<\/span>/', $html, $chipMatches);
    if (!empty($chipMatches[1])) {
        $chips = array_unique(array_map('trim', $chipMatches[1]));
        // Filtreaza valori scurte/irelevante (ex: "Edit")
        $chips = array_values(array_filter($chips, function($c){ return strlen($c) > 2 && $c !== 'Edit'; }));
        $movie['interests'] = $chips;
        // Daca nu avem genuri din JSON-LD, folosim chips ca genuri
        if (empty($movie['genres'])) {
            $movie['genres'] = $chips;
        }
    }

    // ── Cast complet cu roluri si poze din HTML ────────────────────────────────
    $castFromHtml = [];
    preg_match_all('/data-testid="title-cast-item".*?(?=data-testid="title-cast-item"|<ul class="ipc-metadata-list)/s', $html, $castBlocks);
    foreach ($castBlocks[0] as $block) {
        $name = '';
        if (preg_match('/data-testid="title-cast-item__actor"[^>]*>([^<]+)</', $block, $nm)) {
            $name = clean($nm[1]);
        }
        if (!$name) continue;

        // IMDb profile: href="/name/nm3592338/?ref_=tt_cst_t_1"
        $nmId       = '';
        $profileUrl = '';
        if (preg_match('/data-testid="title-cast-item__actor"[^>]*href="\/name\/(nm\d+)[^"]*"/i', $block, $nmp)) {
            $nmId       = $nmp[1];
            $profileUrl = 'https://www.imdb.com/name/' . $nmId . '/';
        }
        // Fallback: orice href="/name/nm..." din bloc
        if (!$nmId && preg_match('/href="\/name\/(nm\d+)\//i', $block, $nmp2)) {
            $nmId       = $nmp2[1];
            $profileUrl = 'https://www.imdb.com/name/' . $nmId . '/';
        }

        // Poza actorului
        $img = '';
        if (preg_match('/class="ipc-image"[^>]+src="([^"]+)"/', $block, $im)) {
            $img = resizeImg($im[1], 'SX120');
        }

        // Personajul jucat
        $character = '';
        if (preg_match('/<span class="sc-8eb6700a-4[^"]*">([^<]+)<\/span>/', $block, $ch)) {
            $character = clean($ch[1]);
        }
        if (!$character && preg_match('/title-cast-item__char[^>]*>[^<]*<span[^>]*>([^<]+)<\/span>/', $block, $ch2)) {
            $character = clean($ch2[1]);
        }

        // Episoade
        $episodes = '';
        if (preg_match('/data-testid="title-cast-item__eps-toggle__large"[^>]*>([^<]+)<\/button>/', $block, $ep)) {
            $episodes = clean($ep[1]);
        }

        // Ani aparitii
        $years = '';
        if (preg_match('/<span>\s*•\s*([\d\–\-]+)\s*<\/span>/', $block, $yr)) {
            $years = clean($yr[1]);
        } elseif (preg_match('/•\s*([\d]{4}[^<]{0,10})</', $block, $yr2)) {
            $years = clean($yr2[1]);
        }

        $castFromHtml[] = [
            'name'       => $name,
            'nmId'       => $nmId,
            'profileUrl' => $profileUrl,
            'image'      => $img,
            'character'  => $character,
            'episodes'   => $episodes,
            'years'      => $years,
        ];
    }

    if (!empty($castFromHtml)) {
        $movie['cast'] = $castFromHtml;
    } else {
        // Fallback mai simplu daca regex-ul de mai sus nu prinde nimic
        preg_match_all('/data-testid="title-cast-item__actor"[^>]*href="\/name\/(nm\d+)[^"]*"[^>]*>([^<]+)</', $html, $actM, PREG_SET_ORDER);
        if (!empty($actM) && empty($movie['cast'])) {
            foreach (array_slice($actM, 0, 20) as $a) {
                $nid = $a[1];
                $movie['cast'][] = [
                    'name'       => clean($a[2]),
                    'nmId'       => $nid,
                    'profileUrl' => 'https://www.imdb.com/name/' . $nid . '/',
                    'image'      => '', 'character' => '', 'episodes' => '', 'years' => ''
                ];
            }
        }
        // Adauga poze la actori din JSON-LD cast daca e disponibil
        if (!empty($movie['cast'])) {
            preg_match_all('/alt="([^"]+)"[^>]*class="ipc-image"[^>]*src="([^"]+)"/', $html, $imgM, PREG_SET_ORDER);
            $imgByName = [];
            foreach ($imgM as $row) {
                $imgByName[strtolower(trim($row[1]))] = resizeImg($row[2], 'SX120');
            }
            foreach ($movie['cast'] as &$actor) {
                $key = strtolower($actor['name']);
                if (isset($imgByName[$key])) $actor['image'] = $imgByName[$key];
            }
            unset($actor);
        }
    }


    // ── Trailer — embed direct pe site ───────────────────────────────────────
    $movie['trailerId'] = '';

    // Metoda 1: data-testid="video-player-slate-overlay" cu href="/video/vi..."
    if (preg_match('/<a[^>]*data-testid="video-player-slate-overlay"[^>]*href="\/video\/(vi\d+)/i', $html, $tm)) {
        $movie['trailerId'] = $tm[1];
    }
    // Metoda 2: ipc-lockup-overlay cu href="/video/vi..." si playlistId (HTML sau plain)
    // Acopera: href="/video/vi1374407449/?playlistId=tt..." si href="/video/vi1374407449/?playlistId=tt...&amp;..."
    if (empty($movie['trailerId'])) {
        if (preg_match('/class="ipc-lockup-overlay[^"]*"[^>]*href="\/video\/(vi\d+)/i', $html, $tm2)) {
            $movie['trailerId'] = $tm2[1];
        }
    }
    // Metoda 3: orice href cu /video/vi si playlistId in URL (trailer oficial)
    if (empty($movie['trailerId'])) {
        if (preg_match('/href="\/video\/(vi\d+)\/?\?playlistId=/i', $html, $tm3)) {
            $movie['trailerId'] = $tm3[1];
        }
    }
    // Metoda 4: orice href="/video/vi..." din pagina
    if (empty($movie['trailerId'])) {
        if (preg_match('/href="\/video\/(vi\d+)\//i', $html, $tm4)) {
            $movie['trailerId'] = $tm4[1];
        }
    }
    // Metoda 5: "videoId":"vi..." din JSON embedded in pagina
    if (empty($movie['trailerId'])) {
        if (preg_match('/"videoId"\s*:\s*"(vi\d+)"/i', $html, $vm)) {
            $movie['trailerId'] = $vm[1];
        }
    }
    if ($movie['trailerId']) {
        $movie['trailer'] = 'https://www.imdb.com/video/imdb/' . $movie['trailerId'] . '/imdb/embed';
    }

    // ── Fotografii — scrape din /title/{id}/mediaindex/ ───────────────────────
    // Pagina mediaindex contine aceleasi data-testid="mosaic-img-*" cu imagini
    $movie['photos'] = [];
    $mediaUrl  = "https://www.imdb.com/title/{$imdbId}/mediaindex/";
    $mediaHtml = fetchUrl($mediaUrl, $ua);
    if ($mediaHtml) {
        // Pattern: ancora cu data-testid="mosaic-img-*" contine <img src="...">
        preg_match_all(
            '/data-testid="mosaic-img-[^"]*"[^>]*>.*?<img[^>]+src="([^"]+)"/s',
            $mediaHtml, $mMatches
        );
        foreach (array_slice($mMatches[1], 0, 12) as $src) {
            $src = trim($src);
            if ($src && strpos($src, 'media-amazon') !== false) {
                // Inlocuieste dimensiunea existenta cu UX500 pentru calitate mai buna
                $src = preg_replace('/_V1_QL\d+_UX\d+[^.]*\./', '_V1_QL75_UX500_.', $src);
                $movie['photos'][] = ['src' => $src];
            }
        }
        // Fallback simplu: toate img cu src media-amazon din pagina
        if (empty($movie['photos'])) {
            preg_match_all('/class="ipc-image"[^>]*src="(https:\/\/m\.media-amazon\.com[^"]+)"/i', $mediaHtml, $imgM);
            foreach (array_slice($imgM[1], 0, 12) as $src) {
                if (strpos($src, '_V1_') !== false) {
                    $src = preg_replace('/_V1_QL\d+_UX\d+[^.]*\./', '_V1_QL75_UX500_.', $src);
                    $movie['photos'][] = ['src' => $src];
                }
            }
        }
    }
    // Fallback final: mosaic-img din pagina principala a filmului
    if (empty($movie['photos'])) {
        preg_match_all('/data-testid="mosaic-img-[^"]*"[^>]*>.*?<img[^>]+src="([^"]+)"/s', $html, $mosaic);
        foreach (array_slice($mosaic[1], 0, 12) as $src) {
            if ($src && strpos($src, 'media-amazon') !== false) {
                $src = preg_replace('/_V1_QL\d+_UX\d+[^.]*\./', '_V1_QL75_UX500_.', $src);
                $movie['photos'][] = ['src' => $src];
            }
        }
    }

    // Cauta sectiunea "Creators" in metadata list (data-testid="title-pc-principal-credit" cu label "Creator")
    preg_match_all('/data-testid="title-pc-principal-credit".*?<\/li>/s', $html, $creditBlocks);
    foreach ($creditBlocks[0] as $block) {
        // Eticheta (Creator, Director, Stars, etc.)
        $label = '';
        if (preg_match('/ipc-metadata-list-item__label[^>]*>([^<]+)</', $block, $lb)) {
            $label = trim($lb[1]);
        }
        if (stripos($label, 'Creator') !== false) {
            preg_match_all('/href="\/name\/nm\d+[^"]*"[^>]*>([^<]+)<\/a>/', $block, $crNames);
            foreach ($crNames[1] as $cn) {
                $n = clean($cn);
                if ($n && !in_array($n, $movie['creators'])) $movie['creators'][] = $n;
            }
        }
    }
    // Fallback: pattern mai larg pentru Creators
    if (empty($movie['creators'])) {
        if (preg_match('/[Cc]reators?\b.*?(<ul[^>]*>.*?<\/ul>)/s', $html, $cSection)) {
            preg_match_all('/href="\/name\/nm\d+[^"]*"[^>]*>([^<]+)<\/a>/', $cSection[1], $crNames);
            foreach ($crNames[1] as $cn) {
                $n = clean($cn);
                if ($n && !in_array($n, $movie['creators'])) $movie['creators'][] = $n;
            }
        }
    }
    // Daca tot nu avem creatori, copiem din writers (dar nu afisam si writers separat)
    if (empty($movie['creators']) && !empty($movie['writers'])) {
        $movie['creators'] = $movie['writers'];
        $movie['writers'] = []; // evita duplicare in UI
    }
    // Daca avem creatori identici cu writers, golim writers
    if (!empty($movie['creators']) && !empty($movie['writers'])) {
        sort($movie['creators']); sort($movie['writers']);
        if ($movie['creators'] === $movie['writers']) $movie['writers'] = [];
    }

    // ── Stars (actori principali din overview) ────────────────────────────────
    // Extrage din data-testid="title-pc-principal-credit" cu label "Stars"
    $movie['stars'] = [];
    foreach ($creditBlocks[0] as $block) {
        $label = '';
        if (preg_match('/ipc-metadata-list-item__label[^>]*>([^<]+)</', $block, $lb)) {
            $label = trim($lb[1]);
        }
        if (stripos($label, 'Star') !== false) {
            preg_match_all('/href="\/name\/nm\d+[^"]*"[^>]*>([^<]+)<\/a>/', $block, $stNames);
            foreach ($stNames[1] as $sn) {
                $n = clean($sn);
                if ($n) $movie['stars'][] = $n;
            }
        }
    }

    // ── Tara si limba din HTML (fallback daca Next.js nu a dat nimic) ─────────
    if (empty($movie['countries'])) {
        // Cauta "Country of origin" sau "Countries of origin"
        if (preg_match('/[Cc]ountr(?:y|ies) of [Oo]rigin.*?(<ul.*?<\/ul>)/s', $html, $cSec)) {
            preg_match_all('/<a[^>]+>([^<]+)<\/a>/', $cSec[1], $cNames);
            foreach ($cNames[1] as $c) {
                $n = clean($c);
                if ($n && strlen($n) > 1) $movie['countries'][] = $n;
            }
        }
    }
    if (empty($movie['languages'])) {
        if (preg_match('/[Ll]anguage.*?(<ul.*?<\/ul>)/s', $html, $lSec)) {
            preg_match_all('/<a[^>]+>([^<]+)<\/a>/', $lSec[1], $lNames);
            foreach ($lNames[1] as $l) {
                $n = clean($l);
                if ($n && strlen($n) > 1) $movie['languages'][] = $n;
            }
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // PASUL 3: Next.js JSON — date suplimentare (buget, box office, premii, etc.)
    // ══════════════════════════════════════════════════════════════════════════
    $next = extractNextData($html);
    if ($next) {
        $atf  = $next['props']['pageProps']['aboveTheFoldData'] ?? [];
        $main = $next['props']['pageProps']['mainColumnData'] ?? [];

        if (empty($movie['title']))  $movie['title']  = $atf['titleText']['text'] ?? '';
        if (empty($movie['rating'])) $movie['rating'] = (string)($atf['ratingsSummary']['aggregateRating'] ?? '');
        if (empty($movie['votes']))  $movie['votes']  = (string)($atf['ratingsSummary']['voteCount'] ?? '');
        if (empty($movie['poster'])) $movie['poster'] = $atf['primaryImage']['url'] ?? '';
        if (empty($movie['year']))   $movie['year']   = (string)($atf['releaseYear']['year'] ?? '');

        $movie['certificate'] = $atf['certificate']['rating'] ?? '';

        // Tari si limbi din Next.js (mai fiabile)
        $cList = $main['countriesOfOrigin']['countries'] ?? [];
        if (!empty($cList)) {
            $movie['countries'] = [];
            foreach ($cList as $c) if (!empty($c['text'])) $movie['countries'][] = $c['text'];
        }
        $lList = $main['spokenLanguages']['spokenLanguages'] ?? [];
        if (!empty($lList)) {
            $movie['languages'] = [];
            foreach ($lList as $l) if (!empty($l['text'])) $movie['languages'][] = $l['text'];
        }

        // Buget
        if (empty($movie['budget'])) {
            $b = $main['productionBudget']['budget'] ?? null;
            if ($b) $movie['budget'] = ($b['currency'] ?? '') . ' ' . number_format((int)($b['amount'] ?? 0));
        }
        // Box office
        $wg = $main['worldwideGross']['total'] ?? null;
        if ($wg) $movie['gross'] = ($wg['currency'] ?? '') . ' ' . number_format((int)($wg['amount'] ?? 0));

        // Premii
        $movie['awards'] = $main['awards']['outro']['text'] ?? '';

        // Creatori din Next.js (pentru seriale)
        if (empty($movie['creators'])) {
            $credits = $atf['principalCredits'] ?? [];
            foreach ($credits as $credit) {
                $cat = $credit['category']['id'] ?? '';
                foreach ($credit['credits'] ?? [] as $p) {
                    $name = $p['name']['nameText']['text'] ?? '';
                    if (!$name) continue;
                    if ($cat === 'director' && !in_array($name, $movie['directors'])) $movie['directors'][] = $name;
                    if ($cat === 'writer'   && !in_array($name, $movie['writers']))   $movie['writers'][]   = $name;
                    if ($cat === 'creator'  && !in_array($name, $movie['creators']))  $movie['creators'][]  = $name;
                }
            }
        }

        // Daca cast-ul din HTML e gol, incearca din Next.js
        if (empty($movie['cast'])) {
            $credits = $atf['principalCredits'] ?? [];
            foreach ($credits as $credit) {
                if (($credit['category']['id'] ?? '') !== 'cast') continue;
                foreach ($credit['credits'] ?? [] as $p) {
                    $name = $p['name']['nameText']['text'] ?? '';
                    $img  = resizeImg($p['name']['primaryImage']['url'] ?? '', 'SX120');
                    if ($name) $movie['cast'][] = ['name' => $name, 'image' => $img, 'character' => '', 'episodes' => '', 'years' => ''];
                }
            }
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // PASUL 4: Fallback-uri meta tags
    // ══════════════════════════════════════════════════════════════════════════
    if (empty($movie['title'])) {
        $t = extractMeta($html, 'og:title') ?? '';
        $movie['title'] = clean(preg_replace('/\s*[\(\-].*$/u', '', $t));
    }
    if (empty($movie['poster']))      $movie['poster']      = extractMeta($html, 'og:image') ?? '';
    if (empty($movie['description'])) $movie['description'] = clean(extractMeta($html, 'og:description') ?? '');

    // ── Sezoane — detectare din browse-episodes-season select ────────────────
    $movie['seasons'] = [];

    // Metoda 1: select cu mai multe sezoane
    // <select id="browse-episodes-season"><option value="3">3</option>...
    if (preg_match('/<select[^>]*id="browse-episodes-season"[^>]*>(.*?)<\/select>/s', $html, $selM)) {
        preg_match_all('/<option[^>]*value="(\d+)"[^>]*>/i', $selM[1], $optM);
        if (!empty($optM[1])) {
            $seasons = array_map('intval', $optM[1]);
            sort($seasons);
            $movie['seasons'] = $seasons;
        }
    }

    // Metoda 2: un singur sezon — link direct href="/title/tt.../episodes/?season=N"
    // ex: <a href="/title/tt3647998/episodes/?season=1&ref_=tt_eps_sn_1">1 season</a>
    if (empty($movie['seasons'])) {
        preg_match_all('/href="\/title\/[^\/]+\/episodes\/\?season=(\d+)[^"]*"/i', $html, $snLinks);
        if (!empty($snLinks[1])) {
            $seasons = array_unique(array_map('intval', $snLinks[1]));
            sort($seasons);
            $movie['seasons'] = array_values($seasons);
        }
    }

    // Metoda 3: tab-season-entry (navigare sezoane in pagina /episodes/)
    if (empty($movie['seasons'])) {
        preg_match_all('/data-testid="tab-season-entry"[^>]*href="\/title\/[^\/]+\/episodes\/\?season=(\d+)/i', $html, $tabM);
        if (!empty($tabM[1])) {
            $seasons = array_unique(array_map('intval', $tabM[1]));
            sort($seasons);
            $movie['seasons'] = array_values($seasons);
        }
    }

    // Metoda 4: data-testid="episodes-browse-episodes" — orice link cu ?season=N
    if (empty($movie['seasons'])) {
        if (preg_match('/data-testid="episodes-browse-episodes".*?(<\/div>\s*<\/div>)/s', $html, $browseM)) {
            preg_match_all('/\?season=(\d+)/i', $browseM[0], $bsM);
            if (!empty($bsM[1])) {
                $seasons = array_unique(array_map('intval', $bsM[1]));
                sort($seasons);
                $movie['seasons'] = array_values($seasons);
            }
        }
    }

    // ── Episoade — scrape fiecare sezon ──────────────────────────────────────
    if (!empty($movie['seasons'])) {
        foreach ($movie['seasons'] as $sNum) {
            $epUrl  = "https://www.imdb.com/title/{$imdbId}/episodes/?season={$sNum}&ref_=ttep";
            $epHtml = fetchUrl($epUrl, $ua);
            if (!$epHtml) continue;
            $episodes = [];
            // Fiecare episod e un <article class="episode-item-wrapper">
            preg_match_all('/<article[^>]*class="[^"]*episode-item-wrapper[^"]*"[^>]*>(.*?)<\/article>/s', $epHtml, $artM);
            foreach ($artM[1] as $art) {
                $ep = ['num' => '', 'title' => '', 'date' => '', 'desc' => '', 'rating' => '', 'img' => ''];

                // Titlu + numar: <div class="ipc-title__text">S1.E1 ∙ Descenso</div>
                if (preg_match('/<div[^>]*class="ipc-title__text"[^>]*>(S\d+\.E(\d+)[^<]*)<\/div>/i', $art, $tM)) {
                    $full = html_entity_decode(trim($tM[1]));
                    $ep['num'] = (int)$tM[2];
                    // Titlul dupa "∙" sau "·"
                    $ep['title'] = trim(preg_replace('/^S\d+\.E\d+\s*[∙·]\s*/u', '', $full));
                }
                // Data: <span class="sc-5372d523-10 ...">Fri, Aug 28, 2015</span>
                if (preg_match('/class="[^"]*knzESm[^"]*"[^>]*>([^<]+)<\/span>/i', $art, $dM)) {
                    $ep['date'] = trim($dM[1]);
                }
                // Descriere din ipc-html-content-inner-div
                if (preg_match('/<div[^>]*class="ipc-html-content-inner-div"[^>]*>(.*?)<\/div>/s', $art, $descM)) {
                    $ep['desc'] = clean(strip_tags($descM[1]));
                }
                // Rating: aria-label="IMDb rating: 8.8"
                if (preg_match('/aria-label="IMDb rating:\s*([\d.]+)"/i', $art, $rM)) {
                    $ep['rating'] = $rM[1];
                }
                // Poza: primul <img class="ipc-image" src="...">
                if (preg_match('/<img[^>]*class="ipc-image"[^>]*src="([^"]+)"/i', $art, $iM)) {
                    $ep['img'] = preg_replace('/_V1_QL\d+_U[XY]\d+[^.]*\./', '_V1_QL75_UX500_.', $iM[1]);
                }

                if ($ep['title']) $episodes[] = $ep;
            }
            if (!empty($episodes)) {
                $movie['episodes'][$sNum] = $episodes;
            }
        }
    }

    // Resize poster la dimensiune mai mare pentru pagina de detalii
    if ($movie['poster']) $movie['poster'] = resizeImg($movie['poster'], 'SX500');

    return $movie;
}

// ── Actor Details — scrape /name/nm... + /name/nm.../bio/ ─────────────────
function getActorDetails($nmId, $ua) {
    $nmId   = preg_replace('/[^a-z0-9]/i', '', $nmId);
    $base   = "https://www.imdb.com/name/{$nmId}/";
    $bioUrl = "https://www.imdb.com/name/{$nmId}/bio/";
    $html   = fetchUrl($base, $ua, 'https://www.imdb.com/');
    $bioHtml= fetchUrl($bioUrl, $ua, $base);

    $a = [
        'nmId'       => $nmId,
        'url'        => $base,
        'name'       => '',
        'suffix'     => '',
        'roles'      => [],
        'photo'      => '',
        'born'       => '',
        'birthName'  => '',
        'nickname'   => '',
        'height'     => '',
        'bio'        => '',
        'trademarks' => [],
        'trivia'     => [],
    ];

    if (!$html) return $a;

    // Nume + suffix (XI)
    if (preg_match('/data-testid="hero__primary-text"[^>]*>([^<]+)</', $html, $m))
        $a['name'] = trim($m[1]);
    if (preg_match('/data-testid="hero__primary-text-suffix"[^>]*>\(([^)]+)\)/', $html, $m))
        $a['suffix'] = trim($m[1]);

    // Roluri: Actor, Producer, Director
    if (preg_match_all('/<li[^>]*class="ipc-inline-list__item"[^>]*>([^<]+)<\/li>/i', $html, $m)) {
        foreach ($m[1] as $r) {
            $r = trim($r);
            if ($r && !preg_match('/^\d/', $r) && strlen($r) < 30)
                $a['roles'][] = $r;
        }
        $a['roles'] = array_unique(array_slice($a['roles'], 0, 5));
    }

    // Poza principala — srcset 280w sau cea mai mare
    if (preg_match('/data-testid="hero__placeholder".*?<img[^>]+src="([^"]+)"[^>]+srcset="([^"]+)"/s', $html, $m)) {
        $srcset = $m[2];
        // Ia cea mai mare din srcset
        $parts = array_map('trim', explode(',', $srcset));
        $last  = end($parts);
        $photo = preg_split('/\s+/', trim($last))[0];
        $a['photo'] = $photo ?: $m[1];
        // Upscale la 500px
        $a['photo'] = preg_replace('/_V1_QL\d+_U[XY]\d+[^.]*\./', '_V1_QL75_UX500_.', $a['photo']);
    } elseif (preg_match('/ipc-poster__poster-image.*?<img[^>]+src="([^"]+)"/s', $html, $m)) {
        $a['photo'] = preg_replace('/_V1_QL\d+_U[XY]\d+[^.]*\./', '_V1_QL75_UX500_.', $m[1]);
    }

    // Bio page
    if ($bioHtml) {
        // Born
        if (preg_match('/id="born"[^>]*>.*?<div[^>]*ipc-html-content-inner-div[^>]*>(.*?)<\/div>/s', $bioHtml, $m))
            $a['born'] = trim(strip_tags($m[1]));

        // Birth name
        if (preg_match('/id="name"[^>]*>.*?<div[^>]*ipc-html-content-inner-div[^>]*>(.*?)<\/div>/s', $bioHtml, $m))
            $a['birthName'] = trim(strip_tags($m[1]));

        // Nickname
        if (preg_match('/id="nicknames"[^>]*>.*?ipc-metadata-list-item__list-content-item[^>]*>(.*?)<\/span>/s', $bioHtml, $m))
            $a['nickname'] = trim(strip_tags($m[1]));

        // Height
        if (preg_match('/id="height"[^>]*>.*?<div[^>]*ipc-html-content-inner-div[^>]*>(.*?)<\/div>/s', $bioHtml, $m))
            $a['height'] = trim(strip_tags($m[1]));

        // Mini bio — primul paragraf, curat
        if (preg_match('/id="mini_bio_0"[^>]*>.*?ipc-html-content-inner-div[^>]*>(.*?)<\/div>\s*<\/div>\s*<\/div>/s', $bioHtml, $m)) {
            $bio = $m[1];
            $bio = preg_replace('/<br\s*\/?>/i', "\n", $bio);
            $bio = strip_tags($bio);
            $bio = preg_replace('/\n{3,}/', "\n\n", $bio);
            $a['bio'] = trim($bio);
        }

        // Trademarks (maxim 3)
        preg_match_all('/id="trademark_\d+"[^>]*>.*?<div[^>]*ipc-html-content-inner-div[^>]*>(.*?)<\/div>/s', $bioHtml, $tm);
        foreach (array_slice($tm[1], 0, 3) as $t)
            $a['trademarks'][] = trim(strip_tags($t));

        // Trivia (maxim 3)
        preg_match_all('/id="trivia_\d+"[^>]*>.*?<div[^>]*ipc-html-content-inner-div[^>]*>(.*?)<\/div>/s', $bioHtml, $tv);
        foreach (array_slice($tv[1], 0, 3) as $t)
            $a['trivia'][] = trim(strip_tags($t));
    }

    return $a;
}

// ═══════════════════════════════════════════════════════════════════════════
// ── ACTOR FILMOGRAPHY SCRAPER ─────────────────────────────────────────────
// ═══════════════════════════════════════════════════════════════════════════
// Parsam pagina /name/nm.../ care contine sectiunea Credits cu toate filmele
// Structura IMDb: sectiuni Actor/Producer/Director, fiecare cu Upcoming/Previous
// li[data-testid="cred_N"] sau li[data-testid="unrel_cred_N"]

// ── Wikidata SPARQL: returneaza filmografia COMPLETA a unui actor dupa IMDb nmId ──
// Nu necesita API key, complet public, fara limita de items
function getActorFilmography($nmId, $ua) {
    $nmId = preg_replace('/[^a-z0-9]/i', '', $nmId);

    // ── PASUL 1: Interogam Wikidata cu SPARQL ──────────────────────────────────
    // Wikidata stie ID-ul IMDb (P345 = IMDb ID) deci nu avem nevoie de conversie
    $sparql = '
SELECT DISTINCT ?film ?filmLabel ?imdbFilm ?year ?roleLabel ?typeLabel WHERE {
  # Gasim actorul dupa IMDb ID
  ?person wdt:P345 "' . $nmId . '" .

  # Filmele in care a jucat / produs / regizat
  {
    ?film wdt:P161 ?person .       # cast member (actor)
    BIND("Actor" AS ?roleLabel)
  } UNION {
    ?film wdt:P57 ?person .        # director
    BIND("Director" AS ?roleLabel)
  } UNION {
    ?film wdt:P162 ?person .       # producer
    BIND("Producer" AS ?roleLabel)
  } UNION {
    ?film wdt:P58 ?person .        # screenwriter
    BIND("Writer" AS ?roleLabel)
  }

  # Tipul (film, TV series, etc.)
  OPTIONAL { ?film wdt:P31 ?type . }

  # IMDb ID al filmului
  OPTIONAL { ?film wdt:P345 ?imdbFilm . }

  # Anul
  OPTIONAL {
    ?film wdt:P577 ?releaseDate .
    BIND(YEAR(?releaseDate) AS ?year)
  }

  SERVICE wikibase:label { bd:serviceParam wikibase:language "en,ro" . }
}
ORDER BY DESC(?year)
LIMIT 500
';

    $url = 'https://query.wikidata.org/sparql?query=' . urlencode(trim($sparql))
         . '&format=json';

    $ctx = stream_context_create(['http' => [
        'method'  => 'GET',
        'header'  => "User-Agent: IMDbScraper/1.0 (filmography lookup)\r\n"
                   . "Accept: application/sparql-results+json\r\n",
        'timeout' => 20,
    ]]);

    $json = @file_get_contents($url, false, $ctx);
    if (!$json) {
        // Fallback la IMDb fullcredits HTML daca Wikidata nu raspunde
        return getActorFilmographyFallback($nmId, $ua);
    }

    $data = json_decode($json, true);
    if (empty($data['results']['bindings'])) {
        return getActorFilmographyFallback($nmId, $ua);
    }

    // ── PASUL 2: Procesam rezultatele Wikidata ─────────────────────────────────
    $films = [];
    $seen  = [];
    $currentYear = (int)date('Y');

    // Map tip Wikidata -> tip afisat
    $typeMap = [
        'television series'      => 'TV Series',
        'television film'        => 'TV Movie',
        'television mini-series' => 'TV Mini-Series',
        'animated series'        => 'TV Series',
        'animated film'          => 'Film',
        'film'                   => 'Film',
        'feature film'           => 'Film',
        'short film'             => 'Short',
        'documentary film'       => 'Documentary',
        'video game'             => 'Video Game',
        'web series'             => 'TV Series',
    ];

    foreach ($data['results']['bindings'] as $row) {
        $title   = $row['filmLabel']['value']  ?? '';
        $ttId    = $row['imdbFilm']['value']   ?? '';
        $year    = $row['year']['value']        ?? '';
        $role    = $row['roleLabel']['value']   ?? 'Actor';
        $rawType = strtolower($row['typeLabel']['value'] ?? '');

        // Ignoram itemi fara titlu sau cu Q-id ca titlu
        if (!$title || preg_match('/^Q\d+$/', $title)) continue;
        // Ignoram daca nu avem ttId IMDb valid
        if (!preg_match('/^tt\d+$/', $ttId)) continue;

        // Deduplicare: acelasi film poate aparea de mai multe ori (mai multi actori)
        $key = $ttId . '_' . $role;
        if (isset($seen[$key])) continue;
        $seen[$key] = true;

        // Tip media
        $type = '';
        foreach ($typeMap as $wdType => $displayType) {
            if (strpos($rawType, $wdType) !== false) {
                $type = $displayType;
                break;
            }
        }

        // Period
        $yearInt = (int)$year;
        $period  = ($yearInt > $currentYear || $yearInt === 0) ? 'Upcoming' : 'Previous';

        // Poster: construim URL IMDb standard (vom incarca lazy in frontend)
        // Nu avem poster direct din Wikidata, dar il vom lua din cache IMDb
        $poster = '';

        $films[] = [
            'ttId'     => $ttId,
            'title'    => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'poster'   => $poster,
            'rating'   => '',
            'role'     => '',          // rolul specific (ex. "Bane") nu e in Wikidata
            'year'     => $year ?: '????',
            'type'     => $type,
            'episodes' => '',
            'status'   => '',
            'category' => ucfirst($role),
            'period'   => $period,
            'url'      => "https://www.imdb.com/title/{$ttId}/",
        ];
    }

    if (empty($films)) {
        return getActorFilmographyFallback($nmId, $ua);
    }

    // Sortare: Upcoming primele, apoi descendent dupa an
    usort($films, function($a, $b) {
        if ($a['period'] !== $b['period']) return $a['period'] === 'Upcoming' ? -1 : 1;
        $ya = (int)$a['year'];
        $yb = (int)$b['year'];
        return $yb - $ya;
    });

    return $films;
}

// ── Fallback: IMDb fullcredits HTML (structura clasica, mai fiabila decat pagina principala)
function getActorFilmographyFallback($nmId, $ua) {
    $url  = "https://www.imdb.com/name/{$nmId}/fullcredits";
    $html = fetchUrl($url, $ua, "https://www.imdb.com/name/{$nmId}/");
    if (!$html) return [];

    $films = [];
    $seen  = [];
    $currentYear = (int)date('Y');

    // fullcredits are structura HTML clasica:
    // <div id="filmo-head-actor">...</div>
    // <div class="filmo-category-section">
    //   <div class="filmo-row odd/even" id="actor-ttXXXXXX">
    //     <b><a href="/title/ttXXX/">Titlu</a></b>
    //     <span class="year_column"> 2024 </span>
    //     <br/> <a href="...">Rol</a>

    // Gasim categoriile si blocurile lor
    preg_match_all(
        '/id="filmo-head-([a-z_\-]+)"[^>]*>.*?<a[^>]*>([^<]+)<\/a>.*?<\/div>\s*'
      . '<div class="filmo-category-section">(.*?)(?=<div id="filmo-head-|$)/si',
        $html, $sections, PREG_SET_ORDER
    );

    // Daca nu gasim structura veche, incercam direct pe filmo-row
    if (empty($sections)) {
        // fallback mai simplu: toate randurile cu id="actor-tt..." sau "director-tt..."
        preg_match_all(
            '/<div[^>]+class="filmo-row[^"]*"[^>]+id="([a-z_\-]+)-(tt\d+)[^"]*"[^>]*>\s*'
          . '(?:<span[^>]*>[^<]*<\/span>\s*)?<b><a[^>]+href="\/title\/(tt\d+)\/[^"]*">([^<]+)<\/a><\/b>'
          . '[^<]*(?:<span class="year_column">([^<]*)<\/span>)?/si',
            $html, $rows, PREG_SET_ORDER
        );
        foreach ($rows as $r) {
            $cat  = ucfirst(str_replace(['-', '_'], ' ', $r[1]));
            $ttId = $r[3];
            $title = trim(html_entity_decode($r[4], ENT_QUOTES, 'UTF-8'));
            $year  = trim(preg_replace('/[^\d]/', '', $r[5] ?? ''));
            if (!$ttId || !$title) continue;
            $key = $ttId . '_' . $cat;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $period = ((int)$year > $currentYear || !$year) ? 'Upcoming' : 'Previous';
            $films[] = [
                'ttId' => $ttId, 'title' => $title, 'poster' => '',
                'rating' => '', 'role' => '', 'year' => $year ?: '????',
                'type' => '', 'episodes' => '', 'status' => '',
                'category' => $cat, 'period' => $period,
                'url' => "https://www.imdb.com/title/{$ttId}/",
            ];
        }
    } else {
        foreach ($sections as $sec) {
            $catRaw = strtolower(trim($sec[1]));
            $cat    = ucfirst($catRaw === 'actress' ? 'Actor' : $catRaw);
            $block  = $sec[3];

            preg_match_all(
                '/<div[^>]+class="filmo-row[^"]*"[^>]+id="[^"]+-?(tt\d+)[^"]*"[^>]*>\s*'
              . '(?:<span[^>]*>[^<]*<\/span>\s*)?<b><a[^>]+href="\/title\/(tt\d+)\/[^"]*">([^<]+)<\/a><\/b>'
              . '[^<]*(?:<span class="year_column">([^<]*)<\/span>)?/si',
                $block, $rows, PREG_SET_ORDER
            );
            foreach ($rows as $r) {
                $ttId  = $r[2];
                $title = trim(html_entity_decode($r[3], ENT_QUOTES, 'UTF-8'));
                $year  = trim(preg_replace('/[^\d]/', '', $r[4] ?? ''));
                if (!$ttId || !$title) continue;
                $key = $ttId . '_' . $cat;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $period = ((int)$year > $currentYear || !$year) ? 'Upcoming' : 'Previous';
                $films[] = [
                    'ttId' => $ttId, 'title' => $title, 'poster' => '',
                    'rating' => '', 'role' => '', 'year' => $year ?: '????',
                    'type' => '', 'episodes' => '', 'status' => '',
                    'category' => $cat, 'period' => $period,
                    'url' => "https://www.imdb.com/title/{$ttId}/",
                ];
            }
        }
    }

    usort($films, function($a, $b) {
        if ($a['period'] !== $b['period']) return $a['period'] === 'Upcoming' ? -1 : 1;
        return (int)$b['year'] - (int)$a['year'];
    });

    return $films;
}

// ── DEBUG: Top250 HTML inspector ──────────────────────────────────────────
if (isset($_GET['mode']) && $_GET['mode'] === 'debug_top') {
    header('Content-Type: text/plain; charset=utf-8');
    $which  = $_GET['type'] ?? 'series';
    $listId = $which === 'series' ? 'ls076986940' : 'ls055592025';
    $url    = $which === 'series' ? 'https://www.imdb.com/chart/toptv/' : 'https://www.imdb.com/chart/top/';

    echo "=== Testing _parseTop250 for: $which ===\n";
    $res = _parseTop250($url, $userAgent);
    echo "Total items returned: " . count($res) . "\n\n";
    foreach (array_slice($res, 0, 10) as $r) {
        echo "#{$r['rank']} [{$r['id']}] {$r['title']} ({$r['year']}) ⭐{$r['rating']}\n";
        echo "  img: " . substr($r['image'],0,80) . "\n";
    }

    echo "\n=== GraphQL API direct test ===\n";
    $graphql = json_encode([
        'query' => 'query { list(id:"'.$listId.'") { items(first:5) { edges { node { listPosition item { ... on Title { id titleText { text } } } } } } } }'
    ]);
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL=>'https://api.graphql.imdb.com/',CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$graphql,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_HTTPHEADER=>['Content-Type: application/json','User-Agent: '.$userAgent,'Referer: https://www.imdb.com/']]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    echo "HTTP: $code\n";
    echo "Response (first 500): " . substr($raw ?: 'EMPTY', 0, 500) . "\n";
    exit;
}

if (isset($_GET['mode']) && $_GET['mode'] === 'debug_actor' && !empty($_GET['id'])) {
    header('Content-Type: text/plain; charset=utf-8');
    $nmId = preg_replace('/[^a-z0-9]/i', '', $_GET['id']);
    $url  = "https://www.imdb.com/name/{$nmId}/";
    $html = fetchUrl($url, $userAgent, 'https://www.imdb.com/');
    
    echo "=== URL: $url ===\n";
    echo "HTML length: " . strlen($html) . "\n\n";
    
    // Test 1: filmo-head sections
    echo "--- TEST 1: filmo-head sections ---\n";
    preg_match_all('/id="filmo-head-([^"]+)"/', $html, $hm);
    if (!empty($hm[1])) {
        foreach ($hm[1] as $h) echo "  FOUND: $h\n";
    } else {
        echo "  NOT FOUND\n";
        // Show first 500 chars to see what we got
        echo substr($html, 0, 500) . "\n";
    }

    // Test 2: filmo-row items
    echo "\n--- TEST 2: filmo-row items ---\n";
    preg_match_all('/<div[^>]+class="filmo-row[^"]*"[^>]+id="[^-]+-?(tt\d+)[^"]*"/', $html, $rm);
    echo "  Total filmo-row: " . count($rm[1]) . "\n";
    foreach (array_slice($rm[1], 0, 5) as $t) echo "    tt: $t\n";

    // Test 3: Actual result
    echo "\n--- TEST 3: getActorFilmography() result ---\n";
    $result = getActorFilmography($nmId, $userAgent);
    echo "  Films found: " . count($result) . "\n";
    $byCat = [];
    foreach ($result as $f) $byCat[$f['category']][] = $f;
    foreach ($byCat as $cat => $catFilms) {
        echo "  [$cat]: " . count($catFilms) . " films\n";
        foreach (array_slice($catFilms, 0, 3) as $f) {
            echo "    [{$f['period']}] {$f['ttId']} — {$f['title']} ({$f['year']}) | rol: {$f['role']}\n";
        }
    }
    exit;
}

// ── POSTER PROXY: ?mode=poster&id=tt... ───────────────────────────────────
// Returneaza URL-ul posterului pentru un ttId, folosit de JS pentru lazy load
// Evita CORS - browserul apeleaza serverul nostru, serverul fetches IMDb
if (isset($_GET['mode']) && $_GET['mode'] === 'poster' && !empty($_GET['id'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=86400'); // cache 24h

    $ttId = preg_replace('/[^a-z0-9]/i', '', $_GET['id']);
    if (!preg_match('/^tt\d+$/i', $ttId)) {
        echo json_encode(['error' => 'invalid id']);
        exit;
    }

    $posterUrl = '';
    $year      = '';
    $type      = '';

    // Metoda 1: IMDb __NEXT_DATA__ din pagina filmului
    $html = fetchUrl("https://www.imdb.com/title/{$ttId}/", $userAgent, 'https://www.imdb.com/');
    if ($html) {
        // Poster din og:image (cel mai rapid, mereu prezent)
        if (preg_match('/<meta\s+property="og:image"\s+content="([^"]+)"/i', $html, $m)) {
            $posterUrl = $m[1];
            // Normalizeaza dimensiunea la 200px latime
            $posterUrl = preg_replace('/_V1_[^.]+\.(jpg|png)/i', '_V1_QL75_UX200_.$1', $posterUrl);
        }
        // An din og:title sau releaseinfo
        if (!$year && preg_match('/og:title.*?(\d{4})/i', $html, $ym)) {
            $year = $ym[1];
        }
        if (!$year && preg_match('/"releaseYear":\{"year":(\d{4})/i', $html, $ym)) {
            $year = $ym[1];
        }
        // Tip din titleType
        if (preg_match('/"titleType":\{"text":"([^"]+)"/i', $html, $tm)) {
            $type = $tm[1];
        } elseif (preg_match('/"@type":"([^"]+)"/', $html, $tm)) {
            $type = $tm[1];
        }
    }

    echo json_encode([
        'ttId'   => $ttId,
        'poster' => $posterUrl,
        'year'   => $year,
        'type'   => $type,
    ]);
    exit;
}



// ── SEO Data Generator ────────────────────────────────────────────────────
// Genereaza date SEO complete (EN + RO) pentru film sau actor
function generateSeoData($data, $type, $ua) {

    if ($type === 'movie') {
        $title       = $data['title']       ?? '';
        $year        = $data['year']        ?? '';
        $rating      = $data['rating']      ?? '';
        $votes       = $data['votes']       ?? '';
        $description = $data['description'] ?? '';
        $poster      = $data['poster']      ?? '';
        $genres      = $data['genres']      ?? $data['interests'] ?? [];
        $directors   = $data['directors']   ?? [];
        $cast        = array_slice(array_column($data['cast'] ?? [], 'name'), 0, 5);
        $stars        = $data['stars']      ?? [];
        $keywords    = $data['keywords']    ?? [];
        $duration    = $data['duration']    ?? '';
        $releaseDate = $data['releaseDate'] ?? '';
        $countries   = $data['countries']   ?? [];
        $languages   = $data['languages']   ?? [];
        $imdbId      = $data['id']          ?? '';
        $imdbUrl     = $data['url']         ?? "https://www.imdb.com/title/{$imdbId}/";
        $certificate = $data['certificate'] ?? '';
        $awards      = $data['awards']      ?? '';
        $budget      = $data['budget']      ?? '';
        $gross       = $data['gross']       ?? '';
        $contentType = (stripos($data['type'] ?? '', 'series') !== false || !empty($data['seasons'])) ? 'TVSeries' : 'Movie';

        // Build keyword list EN
        $kw_en = array_merge(
            $genres,
            $keywords,
            $directors ? array_map(function($d){ return $d . ' film'; }, $directors) : [],
            [$title, $title . ' ' . $year, $title . ' IMDb']
        );
        if ($rating) $kw_en[] = $title . ' rating';
        if ($cast)   $kw_en = array_merge($kw_en, array_slice($cast, 0, 3));
        $kw_en = array_values(array_unique(array_filter($kw_en)));

        // Meta title EN
        $metaTitleEn = $title . ($year ? ' (' . $year . ')' : '');
        if ($rating) $metaTitleEn .= ' — ⭐ ' . $rating . '/10';
        if (strlen($metaTitleEn) > 60) $metaTitleEn = $title . ($year ? ' (' . $year . ')' : '');

        // Meta description EN
        $descEn = $description
            ? $description
            : $title . ($year ? ', released in ' . $year : '') .
              ($rating ? ', rated ' . $rating . '/10' : '') .
              (!empty($genres) ? '. Genre: ' . implode(', ', array_slice($genres, 0, 3)) : '') .
              (!empty($directors) ? '. Directed by ' . implode(', ', array_slice($directors, 0, 2)) . '.' : '.');
        if (strlen($descEn) > 160) $descEn = substr($descEn, 0, 157) . '...';

        // Slug
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $title)) . ($year ? '-' . $year : '');

        // Schema.org JSON-LD EN
        $schemaEn = [
            '@context'    => 'https://schema.org',
            '@type'       => $contentType,
            'name'        => $title,
            'url'         => $imdbUrl,
            'description' => $description,
            'image'       => $poster,
            'datePublished' => $releaseDate ?: $year,
            'genre'       => $genres,
            'inLanguage'  => !empty($languages) ? $languages[0] : 'en',
        ];
        if ($rating && $votes) {
            $schemaEn['aggregateRating'] = ['@type'=>'AggregateRating','ratingValue'=>$rating,'ratingCount'=>(int)$votes,'bestRating'=>'10','worstRating'=>'1'];
        }
        if (!empty($directors)) {
            $schemaEn['director'] = array_map(function($d){ return ['@type'=>'Person','name'=>$d]; }, $directors);
        }
        if (!empty($cast)) {
            $schemaEn['actor'] = array_map(function($a){ return ['@type'=>'Person','name'=>$a]; }, $cast);
        }
        if ($duration) $schemaEn['duration'] = $duration;
        if ($contentType === 'Movie' && $budget) $schemaEn['productionBudget'] = $budget;

        // ── Translate to Romanian via proxy ──────────────────────────────
        $descRo     = _translateText($descEn, 'ro', $ua);
        $awardsRo   = $awards ? _translateText($awards, 'ro', $ua) : '';

        // Keywords RO (traduse + specifice)
        $kw_ro = array_filter(array_merge(
            array_map(function($g) use ($ua){ return _translateText($g, 'ro', $ua); }, array_slice($genres, 0, 4)),
            [$title, $title . ' ' . $year, $title . ' IMDb', $title . ' online', $title . ' subtitrat']
        ));
        $kw_ro = array_values(array_unique($kw_ro));

        $metaTitleRo = $title . ($year ? ' (' . $year . ')' : '');
        if ($rating) $metaTitleRo .= ' — ⭐ ' . $rating . '/10';
        if (strlen($metaTitleRo) > 60) $metaTitleRo = $title . ($year ? ' (' . $year . ')' : '');

        $schemaRo = $schemaEn;
        $schemaRo['description']    = $descRo;
        $schemaRo['inLanguage']     = 'ro';

        return [
            'type'   => 'movie',
            'id'     => $imdbId,
            'title'  => $title,
            'year'   => $year,
            'poster' => $poster,
            'en' => [
                'meta_title'       => $metaTitleEn,
                'meta_description' => $descEn,
                'meta_keywords'    => implode(', ', $kw_en),
                'keywords_array'   => $kw_en,
                'og_title'         => $metaTitleEn,
                'og_description'   => $descEn,
                'og_image'         => $poster,
                'og_type'          => $contentType === 'Movie' ? 'video.movie' : 'video.tv_show',
                'og_url'           => $imdbUrl,
                'twitter_title'    => $metaTitleEn,
                'twitter_description' => $descEn,
                'twitter_image'    => $poster,
                'canonical_url'    => $imdbUrl,
                'slug'             => $slug,
                'schema_org'       => $schemaEn,
                'html_tags'        => _buildHtmlTagsMovie($metaTitleEn, $descEn, $kw_en, $poster, $imdbUrl, $contentType === 'Movie' ? 'video.movie' : 'video.tv_show'),
            ],
            'ro' => [
                'meta_title'       => $metaTitleRo,
                'meta_description' => $descRo,
                'meta_keywords'    => implode(', ', $kw_ro),
                'keywords_array'   => $kw_ro,
                'og_title'         => $metaTitleRo,
                'og_description'   => $descRo,
                'og_image'         => $poster,
                'og_type'          => $contentType === 'Movie' ? 'video.movie' : 'video.tv_show',
                'og_url'           => $imdbUrl,
                'twitter_title'    => $metaTitleRo,
                'twitter_description' => $descRo,
                'twitter_image'    => $poster,
                'canonical_url'    => $imdbUrl,
                'slug'             => $slug,
                'schema_org'       => $schemaRo,
                'html_tags'        => _buildHtmlTagsMovie($metaTitleRo, $descRo, $kw_ro, $poster, $imdbUrl, $contentType === 'Movie' ? 'video.movie' : 'video.tv_show'),
            ],
            'extra' => [
                'imdb_url'    => $imdbUrl,
                'rating'      => $rating,
                'votes'       => $votes,
                'genres'      => $genres,
                'directors'   => $directors,
                'top_cast'    => $cast,
                'duration'    => $duration,
                'certificate' => $certificate,
                'release_date'=> $releaseDate,
                'countries'   => $countries,
                'languages'   => $languages,
                'awards'      => $awards,
                'awards_ro'   => $awardsRo,
                'budget'      => $budget,
                'gross'       => $gross,
            ],
            'generated_at' => date('Y-m-d H:i:s'),
        ];

    } elseif ($type === 'actor') {
        $name        = $data['name']        ?? '';
        $nmId        = $data['nmId']        ?? '';
        $photo       = $data['photo']       ?? '';
        $bio         = $data['bio']         ?? '';
        $born        = $data['born']        ?? '';
        $birthName   = $data['birthName']   ?? '';
        $height      = $data['height']      ?? '';
        $roles       = $data['roles']       ?? [];
        $trademarks  = $data['trademarks']  ?? [];
        $imdbUrl     = $data['url']         ?? "https://www.imdb.com/name/{$nmId}/";

        // Known for (filmography passed as extra param)
        $knownFor    = $data['_knownFor']   ?? [];

        $rolesStr = is_array($roles) ? implode(', ', $roles) : $roles;

        // Descriere EN
        $descEn = $bio
            ? (strlen($bio) > 160 ? substr($bio, 0, 157) . '...' : $bio)
            : $name . ($rolesStr ? ', ' . $rolesStr : '') .
              ($born ? '. Born: ' . $born . '.' : '.') .
              (!empty($knownFor) ? ' Known for: ' . implode(', ', array_slice($knownFor, 0, 3)) . '.' : '');
        if (strlen($descEn) > 160) $descEn = substr($descEn, 0, 157) . '...';

        // Meta title EN
        $metaTitleEn = $name . ($rolesStr ? ' — ' . $rolesStr : '');
        if (strlen($metaTitleEn) > 60) $metaTitleEn = $name;

        // Keywords EN
        $kw_en = array_filter(array_merge(
            [$name, $name . ' actor', $name . ' movies', $name . ' biography', $name . ' IMDb'],
            is_array($roles) ? array_map(function($r) use ($name){ return $name . ' ' . strtolower($r); }, $roles) : [],
            array_slice($knownFor, 0, 4)
        ));
        $kw_en = array_values(array_unique($kw_en));

        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)) . ($nmId ? '-' . $nmId : '');

        // Schema.org
        $schemaEn = [
            '@context'    => 'https://schema.org',
            '@type'       => 'Person',
            'name'        => $name,
            'url'         => $imdbUrl,
            'image'       => $photo,
            'description' => $bio ?: $descEn,
            'jobTitle'    => is_array($roles) ? ($roles[0] ?? '') : $roles,
            'sameAs'      => [$imdbUrl],
        ];
        if ($born)  $schemaEn['birthDate'] = $born;
        if ($birthName) $schemaEn['alternateName'] = $birthName;
        if ($height) $schemaEn['height'] = $height;
        if (!empty($knownFor)) {
            $schemaEn['performerIn'] = array_map(function($t){ return ['@type'=>'Movie','name'=>$t]; }, array_slice($knownFor, 0, 5));
        }

        // Romanian
        $descRo     = $bio ? _translateText(substr($bio, 0, 400), 'ro', $ua) : '';
        if (!$descRo) {
            $descRo = $name . ($rolesStr ? ', ' . $rolesStr : '') .
                ($born ? '. Născut: ' . $born . '.' : '.') .
                (!empty($knownFor) ? ' Cunoscut din: ' . implode(', ', array_slice($knownFor, 0, 3)) . '.' : '');
        }
        if (strlen($descRo) > 160) $descRo = substr($descRo, 0, 157) . '...';

        $metaTitleRo = $name . ($rolesStr ? ' — ' . $rolesStr : '');
        if (strlen($metaTitleRo) > 60) $metaTitleRo = $name;

        $kw_ro = array_filter(array_merge(
            [$name, $name . ' actor', $name . ' filme', $name . ' biografie', $name . ' IMDb'],
            is_array($roles) ? array_map(function($r) use ($name){ return $name . ' ' . strtolower($r); }, $roles) : []
        ));
        $kw_ro = array_values(array_unique($kw_ro));

        $schemaRo = $schemaEn;
        $schemaRo['description'] = $descRo;

        return [
            'type'   => 'actor',
            'id'     => $nmId,
            'name'   => $name,
            'photo'  => $photo,
            'en' => [
                'meta_title'       => $metaTitleEn,
                'meta_description' => $descEn,
                'meta_keywords'    => implode(', ', $kw_en),
                'keywords_array'   => $kw_en,
                'og_title'         => $metaTitleEn,
                'og_description'   => $descEn,
                'og_image'         => $photo,
                'og_type'          => 'profile',
                'og_url'           => $imdbUrl,
                'twitter_title'    => $metaTitleEn,
                'twitter_description' => $descEn,
                'twitter_image'    => $photo,
                'canonical_url'    => $imdbUrl,
                'slug'             => $slug,
                'schema_org'       => $schemaEn,
                'html_tags'        => _buildHtmlTagsActor($metaTitleEn, $descEn, $kw_en, $photo, $imdbUrl),
            ],
            'ro' => [
                'meta_title'       => $metaTitleRo,
                'meta_description' => $descRo,
                'meta_keywords'    => implode(', ', $kw_ro),
                'keywords_array'   => $kw_ro,
                'og_title'         => $metaTitleRo,
                'og_description'   => $descRo,
                'og_image'         => $photo,
                'og_type'          => 'profile',
                'og_url'           => $imdbUrl,
                'twitter_title'    => $metaTitleRo,
                'twitter_description' => $descRo,
                'twitter_image'    => $photo,
                'canonical_url'    => $imdbUrl,
                'slug'             => $slug,
                'schema_org'       => $schemaRo,
                'html_tags'        => _buildHtmlTagsActor($metaTitleRo, $descRo, $kw_ro, $photo, $imdbUrl),
            ],
            'extra' => [
                'imdb_url'   => $imdbUrl,
                'born'       => $born,
                'birth_name' => $birthName,
                'height'     => $height,
                'roles'      => $roles,
                'trademarks' => $trademarks,
                'known_for'  => $knownFor,
            ],
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }
    return [];
}

function _translateText($text, $lang, $ua) {
    if (!$text) return '';
    $url = 'https://translate.googleapis.com/translate_a/single?client=gtx&sl=auto&tl=' . urlencode($lang) . '&dt=t&q=' . urlencode(substr($text, 0, 1000));
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL=>$url,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_USERAGENT=>'Mozilla/5.0',CURLOPT_SSL_VERIFYPEER=>false]);
    $raw = curl_exec($ch); curl_close($ch);
    if (!$raw) return '';
    $d = json_decode($raw, true);
    $out = '';
    foreach ($d[0] ?? [] as $part) if (!empty($part[0])) $out .= $part[0];
    return $out;
}

function _buildHtmlTagsMovie($title, $desc, $kws, $image, $url, $ogType) {
    $kStr = htmlspecialchars(implode(', ', $kws));
    $t = htmlspecialchars($title); $d = htmlspecialchars($desc); $i = htmlspecialchars($image); $u = htmlspecialchars($url);
    return "<title>{$t}</title>\n"
         . "<meta name=\"description\" content=\"{$d}\">\n"
         . "<meta name=\"keywords\" content=\"{$kStr}\">\n"
         . "<meta name=\"robots\" content=\"index, follow\">\n"
         . "<link rel=\"canonical\" href=\"{$u}\">\n"
         . "<!-- Open Graph -->\n"
         . "<meta property=\"og:type\" content=\"{$ogType}\">\n"
         . "<meta property=\"og:title\" content=\"{$t}\">\n"
         . "<meta property=\"og:description\" content=\"{$d}\">\n"
         . "<meta property=\"og:image\" content=\"{$i}\">\n"
         . "<meta property=\"og:url\" content=\"{$u}\">\n"
         . "<meta property=\"og:site_name\" content=\"MovieExplorer\">\n"
         . "<!-- Twitter Card -->\n"
         . "<meta name=\"twitter:card\" content=\"summary_large_image\">\n"
         . "<meta name=\"twitter:title\" content=\"{$t}\">\n"
         . "<meta name=\"twitter:description\" content=\"{$d}\">\n"
         . "<meta name=\"twitter:image\" content=\"{$i}\">";
}

function _buildHtmlTagsActor($title, $desc, $kws, $image, $url) {
    return _buildHtmlTagsMovie($title, $desc, $kws, $image, $url, 'profile');
}

// YouTube trailers: ?mode=yt_trailers&id=tt...
function getYoutubeTrailers($title, $year, $ua, $limit = 6) {
    $query = $title . ($year ? ' ' . $year : '') . ' official trailer';
    $url   = 'https://www.youtube.com/results?search_query=' . urlencode($query);
    $html  = fetchUrl($url, $ua, 'https://www.youtube.com/');
    $results = [];
    if (!$html) return $results;
    if (preg_match('/var ytInitialData\s*=\s*(\{.+?\});\s*<\/script>/s', $html, $m)) {
        $data  = json_decode($m[1], true);
        $items = $data['contents']['twoColumnSearchResultsRenderer']['primaryContents']
                     ['sectionListRenderer']['contents'][0]['itemSectionRenderer']['contents'] ?? [];
        foreach ($items as $item) {
            $vid = $item['videoRenderer'] ?? null;
            if (!$vid) continue;
            $videoId = $vid['videoId'] ?? '';
            if (!$videoId) continue;
            $thumbs  = $vid['thumbnail']['thumbnails'] ?? [];
            $thumb   = !empty($thumbs) ? end($thumbs)['url'] : '';
            $results[] = [
                'videoId'   => $videoId,
                'title'     => $vid['title']['runs'][0]['text'] ?? '',
                'channel'   => $vid['ownerText']['runs'][0]['text'] ?? '',
                'duration'  => $vid['lengthText']['simpleText'] ?? '',
                'views'     => $vid['viewCountText']['simpleText'] ?? $vid['viewCountText']['runs'][0]['text'] ?? '',
                'thumbnail' => $thumb,
                'url'       => 'https://www.youtube.com/watch?v=' . $videoId,
                'embed'     => 'https://www.youtube.com/embed/' . $videoId,
            ];
            if (count($results) >= $limit) break;
        }
    }
    if (empty($results)) {
        preg_match_all('/"videoId"\s*:\s*"([a-zA-Z0-9_-]{11})"/i', $html, $vm);
        $seen = [];
        foreach ($vm[1] as $vid) {
            if (isset($seen[$vid])) continue;
            $seen[$vid] = true;
            $results[] = [
                'videoId' => $vid, 'title' => '', 'channel' => '',
                'duration' => '', 'views' => '',
                'thumbnail' => 'https://i.ytimg.com/vi/' . $vid . '/hqdefault.jpg',
                'url'   => 'https://www.youtube.com/watch?v=' . $vid,
                'embed' => 'https://www.youtube.com/embed/' . $vid,
            ];
            if (count($results) >= $limit) break;
        }
    }
    return $results;
}

$rawMode = $_GET['mode'] ?? 'home';



// ── DEBUG structura Next.js top250: ?mode=debug_top250_struct&type=movies ─
if (isset($_GET['mode']) && $_GET['mode'] === 'debug_top250_struct') {
    header('Content-Type: application/json; charset=utf-8');
    $type = ($_GET['type'] ?? 'movies') === 'series' ? 'series' : 'movies';
    $url  = $type === 'series' ? 'https://www.imdb.com/chart/toptv/' : 'https://www.imdb.com/chart/top/';
    $html = fetchUrl($url, $userAgent);
    $next = extractNextData($html);

    // Find edges via possiblePaths
    $edges = null;
    $foundPath = '';
    $possiblePaths = [
        ['props','pageProps','pageData','chartTitles','edges'],
        ['props','pageProps','pageData','chartTitles','items'],
        ['props','pageProps','chartTitles','edges'],
        ['props','pageProps','chartTitles','items'],
    ];
    foreach ($possiblePaths as $path) {
        $node = $next;
        foreach ($path as $k) { $node = $node[$k] ?? null; if ($node === null) break; }
        if (!empty($node)) { $edges = $node; $foundPath = implode('.', $path); break; }
    }

    // Take first edge and dump its full structure
    $firstEdge = $edges ? $edges[0] : null;
    $firstNode = null;
    if ($firstEdge) {
        $firstNode = isset($firstEdge['node']) ? $firstEdge['node'] : $firstEdge;
    }

    // Also try to find any key that contains image data
    $imageKeys = [];
    if ($firstNode) {
        array_walk_recursive($firstNode, function($val, $key) use (&$imageKeys) {
            if (stripos($key, 'image') !== false || stripos($key, 'url') !== false || stripos($key, 'photo') !== false) {
                $imageKeys[$key] = is_string($val) ? substr($val, 0, 120) : gettype($val);
            }
        });
    }

    echo json_encode([
        'html_length'    => strlen($html),
        'next_data_found'=> !empty($next),
        'found_path'     => $foundPath,
        'total_edges'    => $edges ? count($edges) : 0,
        'first_node_keys'=> $firstNode ? array_keys($firstNode) : [],
        'image_related_keys' => $imageKeys,
        'first_node_full'=> $firstNode,  // full dump of first item
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// ── TEST Top250 vs Popular: ?mode=test_top250 ─────────────────────────────
if ($rawMode === 'test_top250') {
    $t = microtime(true);
    $type = ($_GET['type'] ?? 'movies') === 'series' ? 'series' : 'movies';
    $list = $type === 'series' ? getTop250Series($userAgent) : getTop250Movies($userAgent);
    $elapsed = round(microtime(true) - $t, 2);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo json_encode([
        'type'        => $type,
        'count'       => count($list),
        'elapsed_sec' => $elapsed,
        'first_10'    => array_slice($list, 0, 10),
        'last_5'      => array_slice($list, -5),
        'has_images'  => count(array_filter($list, fn($x) => !empty($x['image']))),
        'has_ratings' => count(array_filter($list, fn($x) => !empty($x['rating']))),
        'has_years'   => count(array_filter($list, fn($x) => !empty($x['year']))),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($rawMode === 'yt_trailers' && !empty($_GET['id'])) {
    $jId = preg_replace('/[^a-z0-9]/i', '', $_GET['id']);
    $title = trim($_GET['title'] ?? '');
    $year  = trim($_GET['year'] ?? '');
    if (!$title) { $d = getMovieDetails($jId, $userAgent); $title = $d['title'] ?? ''; $year = $d['year'] ?? ''; }
    $trailers = getYoutubeTrailers($title, $year, $userAgent);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(['query' => $title . ($year ? ' ' . $year : '') . ' official trailer', 'found' => count($trailers), 'trailers' => $trailers ?: 'not found'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($rawMode === 'json_search' && !empty($_GET['q'])) {
    $q = trim($_GET['q']);
    $results = searchMovies($q, $userAgent);
    $export  = ['query' => $q, 'total' => count($results), 'results' => $results, 'exported_at' => date('Y-m-d H:i:s'), 'source' => 'IMDb'];
    $json    = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $slug    = 'search_' . preg_replace('/[^a-z0-9]+/i', '_', strtolower($q));
    if (!empty($_GET['download'])) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $slug . '.json"');
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
    }
    echo $json; exit;
}

if ($rawMode === 'json' && !empty($_GET['id'])) {
    $jId  = preg_replace('/[^a-z0-9]/i', '', $_GET['id']);
    $data = getMovieDetails($jId, $userAgent);
    $export = array_filter($data, function($v){ return is_array($v) ? !empty($v) : ($v !== '' && $v !== null); });
    $export['exported_at'] = date('Y-m-d H:i:s');
    $export['source']      = 'IMDb';
    $export['imdb_url']    = "https://www.imdb.com/title/{$jId}/";
    $ytResults = getYoutubeTrailers($data['title'] ?? '', $data['year'] ?? '', $userAgent);
    $export['youtubeTrailers'] = !empty($ytResults) ? $ytResults : 'not found';
    $export['seo'] = generateSeoData($data, 'movie', $userAgent);
    $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $slug = preg_replace('/[^a-z0-9]+/i', '_', strtolower($data['title'] ?: $jId)) . '_' . $jId;
    if (!empty($_GET['download'])) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $slug . '.json"');
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
    }
    echo $json; exit;
}

// ── JSON SEO standalone: ?mode=json_seo&id=tt...|nm...&type=movie|actor ──
if ($rawMode === 'json_seo' && !empty($_GET['id'])) {
    $jId   = preg_replace('/[^a-z0-9]/i', '', $_GET['id']);
    $iType = $_GET['type'] ?? (str_starts_with($jId, 'nm') ? 'actor' : 'movie');
    if ($iType === 'actor') {
        $aData  = getActorDetails($jId, $userAgent);
        $aFilms = getActorFilmography($jId, $userAgent);
        $knownFor = array_slice(array_column(array_filter($aFilms, function($f){ return $f['category']==='Actor'; }), 'title'), 0, 6);
        $aData['_knownFor'] = $knownFor;
        $seo = generateSeoData($aData, 'actor', $userAgent);
    } else {
        $data = getMovieDetails($jId, $userAgent);
        $seo  = generateSeoData($data, 'movie', $userAgent);
    }
    $json = json_encode($seo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $slug = 'seo_' . $jId;
    if (!empty($_GET['download'])) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $slug . '.json"');
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
    }
    echo $json; exit;
}

// ── JSON TOP250: ?mode=json_top&type=movies|series ────────────────────────
if ($rawMode === 'json_top' && !empty($_GET['type'])) {
    $tp   = $_GET['type'] === 'series' ? 'series' : 'movies';
    $list = $tp === 'series' ? getTop250Series($userAgent) : getTop250Movies($userAgent);
    $export = ['type'=>$tp,'total'=>count($list),'list'=>$list,'exported_at'=>date('Y-m-d H:i:s'),'source'=>'IMDb'];
    $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!empty($_GET['download'])) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="imdb_top250_'.$tp.'.json"');
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
    }
    echo $json; exit;
}

// ── SUGGEST: ?mode=suggest&q=... ──────────────────────────────────────────
// Sugestii de cautare prin IMDb suggest API (proxy PHP pt CORS)
if ($rawMode === 'suggest' && !empty($_GET['q'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    $q   = substr(trim($_GET['q']), 0, 80);
    $key = strtolower(substr(preg_replace('/[^a-z0-9]/i', '', $q), 0, 1));
    if (!$key) { echo '[]'; exit; }
    $url = 'https://v3.sg.media-imdb.com/suggestion/x/' . urlencode($q) . '.json';
    $ch  = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Referer: https://www.imdb.com/'],
    ]);
    $raw = curl_exec($ch); curl_close($ch);
    $data = json_decode($raw ?: '', true);
    $out  = [];
    foreach (($data['d'] ?? []) as $item) {
        $id    = $item['id'] ?? '';
        $label = $item['l'] ?? '';
        $year  = $item['y'] ?? '';
        $type  = $item['q'] ?? '';
        $img   = $item['i']['imageUrl'] ?? '';
        if (!$id || !$label) continue;
        $isPerson = str_starts_with($id, 'nm');
        // Normalizeaza tipul
        $typeMap = ['feature'=>'Film','tv series'=>'TV Series','tv movie'=>'TV Movie',
                    'tv mini series'=>'TV Mini-Series','short'=>'Short','video game'=>'Video Game'];
        $typeDisp = $typeMap[strtolower($type)] ?? ($type ?: ($isPerson ? 'Actor' : ''));
        $out[] = ['id'=>$id,'label'=>$label,'year'=>$year,'type'=>$typeDisp,'img'=>$img,'isPerson'=>$isPerson];
        if (count($out) >= 8) break;
    }
    echo json_encode($out);
    exit;
}


if ($rawMode === 'json_actor' && !empty($_GET['id'])) {
    $jNm   = preg_replace('/[^a-z0-9]/i', '', $_GET['id']);
    $aData = getActorDetails($jNm, $userAgent);
    $aFilms = getActorFilmography($jNm, $userAgent);
    $filmsByCat = [];
    foreach ($aFilms as $f) $filmsByCat[$f['category']][] = $f;
    $aKnownFor = array_slice(array_column(array_filter($aFilms, function($f){ return $f['category']==='Actor'; }), 'title'), 0, 6);
    $aData['_knownFor'] = $aKnownFor;
    $export = [
        'nmId'        => $jNm,
        'imdb_url'    => "https://www.imdb.com/name/{$jNm}/",
        'name'        => $aData['name']       ?? '',
        'roles'       => $aData['roles']      ?? '',
        'photo'       => $aData['photo']      ?? '',
        'born'        => $aData['born']        ?? '',
        'bio'         => $aData['bio']         ?? '',
        'trivia'      => $aData['trivia']      ?? [],
        'trademarks'  => $aData['trademarks']  ?? [],
        'total_films' => count($aFilms),
        'filmography' => $filmsByCat,
        'seo'         => generateSeoData($aData, 'actor', $userAgent),
        'exported_at' => date('Y-m-d H:i:s'),
        'source'      => 'IMDb + Wikidata',
    ];
    $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $slug = preg_replace('/[^a-z0-9]+/i', '_', strtolower($aData['name'] ?? $jNm)) . '_' . $jNm;
    if (!empty($_GET['download'])) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $slug . '.json"');
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
    }
    echo $json; exit;
}

// ── TRANSLATE PROXY: ?mode=translate&text=...&lang=ro ─────────────────────
// Proxy server-side pentru Google Translate (evita CORS din browser)
if ($rawMode === 'translate' && !empty($_GET['text'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    $text   = substr(trim($_GET['text']), 0, 2000);
    $target = preg_replace('/[^a-z-]/i', '', $_GET['lang'] ?? 'ro');
    if (!$target) $target = 'ro';

    // Google Translate unofficial endpoint
    $url = 'https://translate.googleapis.com/translate_a/single?client=gtx'
         . '&sl=auto&tl=' . urlencode($target)
         . '&dt=t&q=' . urlencode($text);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);

    $result = '';
    if ($raw) {
        $data = json_decode($raw, true);
        if (!empty($data[0])) {
            foreach ($data[0] as $part) {
                if (!empty($part[0])) $result .= $part[0];
            }
        }
    }
    echo json_encode(['translated' => $result, 'target' => $target]);
    exit;
}



$mode   = $_GET['mode'] ?? 'home';
$query  = trim($_GET['q'] ?? '');
$imdbId = preg_replace('/[^a-z0-9]/i', '', $_GET['id'] ?? '');
$nmId   = preg_replace('/[^a-z0-9]/i', '', $_GET['id'] ?? '');

$searchResults  = [];
$popularResults = [];
$top250Movies   = [];
$top250Series   = [];
$movieDetails   = null;
$actorDetails   = null;
$actorFilms     = null;
$error          = '';

if ($mode === 'search' && $query !== '') {
    $searchResults = searchMovies($query, $userAgent);
    if (empty($searchResults)) $error = 'Niciun rezultat găsit pentru "' . htmlspecialchars($query) . '"';
} elseif ($mode === 'popular') {
    $popularResults = getTopPopular($userAgent);
    if (empty($popularResults)) $error = 'Nu am putut încărca filmele populare.';
} elseif ($mode === 'top250movies') {
    $top250Movies = getTop250Movies($userAgent);
    if (empty($top250Movies)) $error = 'Nu am putut încărca Top 250 Filme.';
} elseif ($mode === 'top250series') {
    $top250Series = getTop250Series($userAgent);
    if (empty($top250Series)) $error = 'Nu am putut încărca Top 250 Seriale.';
} elseif ($mode === 'details' && $imdbId) {
    $movieDetails = getMovieDetails($imdbId, $userAgent);
    if (empty($movieDetails['title'])) $error = 'Filmul nu a putut fi încărcat.';
} elseif ($mode === 'actor' && $nmId) {
    $actorDetails = getActorDetails($nmId, $userAgent);
    $actorFilms   = getActorFilmography($nmId, $userAgent);
    if (empty($actorDetails['name'])) $error = 'Actorul nu a putut fi încărcat.';
}

$scriptName = basename($_SERVER['PHP_SELF']);

// Titlu pagina dinamic
$pageTitle = 'Movie Explorer';
if ($mode === 'details' && !empty($movieDetails['title'])) $pageTitle .= ' — ' . $movieDetails['title'];
if ($mode === 'actor' && !empty($actorDetails['name']))    $pageTitle .= ' — ' . $actorDetails['name'];
if ($mode === 'search' && $query)                          $pageTitle .= ' — ' . $query;

?><!DOCTYPE html>
<html lang="ro">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=htmlspecialchars($pageTitle)?></title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --bg:#0d0d0d;--surface:#181818;--card:#1f1f1f;--border:#2a2a2a;
  --gold:#f5c518;--accent:#e50914;--text:#e5e5e5;--muted:#888;--r:10px
}
body{background:var(--bg);color:var(--text);font-family:'Segoe UI',Arial,sans-serif;min-height:100vh}
a{color:inherit;text-decoration:none}

/* ── HEADER ── */
header{
  background:linear-gradient(135deg,#0d0d0d,#1a1a1a);
  border-bottom:2px solid var(--gold);
  padding:10px 16px;
  display:flex;align-items:center;gap:10px;flex-wrap:wrap;
  position:sticky;top:0;z-index:200;
  box-shadow:0 4px 20px rgba(0,0,0,.6)
}
.logo{font-size:1.45rem;font-weight:900;color:var(--gold);white-space:nowrap;flex-shrink:0}
.logo span{color:var(--accent)}

/* Search wrap + autocomplete */
.sf-wrap{flex:1;min-width:180px;position:relative;order:2}
.sf{display:flex}
.sf input{flex:1;padding:9px 13px;border-radius:8px 0 0 8px;border:2px solid var(--border);background:var(--surface);color:var(--text);font-size:.92rem;outline:none;transition:border .2s;min-width:0}
.sf input:focus{border-color:var(--gold)}
.sf button{padding:9px 15px;border-radius:0 8px 8px 0;border:none;background:var(--gold);color:#000;font-weight:700;cursor:pointer;flex-shrink:0}
.sf button:hover{background:#ffd700}

/* Autocomplete suggest box */
.suggest-box{display:none;position:absolute;top:calc(100% + 4px);left:0;right:0;background:#1a1a1a;border:1px solid #333;border-radius:8px;z-index:9999;overflow:hidden;box-shadow:0 8px 32px rgba(0,0,0,.7)}
.suggest-box.open{display:block}
.sg-item{display:flex;align-items:center;gap:10px;padding:9px 13px;cursor:pointer;transition:background .15s;text-decoration:none;color:var(--text)}
.sg-item:hover,.sg-item.focused{background:#252525}
.sg-img{width:30px;height:44px;object-fit:cover;border-radius:3px;background:#111;flex-shrink:0}
.sg-img-ph{width:30px;height:44px;background:#222;border-radius:3px;display:flex;align-items:center;justify-content:center;font-size:.9rem;flex-shrink:0}
.sg-label{font-size:.88rem;font-weight:600;flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sg-meta{font-size:.72rem;color:#666;white-space:nowrap}
.sg-type{font-size:.65rem;padding:1px 5px;border-radius:3px;background:#252525;color:#888;margin-left:4px}

/* Top nav */
.top-nav{display:flex;gap:6px;flex-wrap:wrap;order:3;width:100%}
.nav-btn{padding:6px 12px;border-radius:7px;border:1.5px solid #333;color:#888;font-size:.8rem;font-weight:700;white-space:nowrap;transition:all .18s;background:transparent}
.nav-btn:hover{border-color:var(--gold);color:var(--gold)}
.nav-btn.active{border-color:var(--gold);color:var(--gold);background:rgba(245,197,24,.08)}

/* Mobile: logo stanga, search full width jos, nav sub */
@media(max-width:640px){
  header{padding:8px 12px;gap:8px}
  .logo{order:1;font-size:1.25rem}
  .sf-wrap{order:3;width:100%;min-width:0}
  .top-nav{order:2;width:100%;gap:4px}
  .nav-btn{font-size:.72rem;padding:5px 9px}
}

/* ── BUTOANE ── */
.btn{display:inline-flex;align-items:center;gap:5px;padding:8px 15px;border-radius:8px;border:none;font-size:.88rem;font-weight:700;cursor:pointer;transition:all .2s}
.btn-red{background:var(--accent);color:#fff}
.btn-red:hover{background:#c40812}
.btn-ol{background:transparent;border:2px solid var(--gold);color:var(--gold)}
.btn-ol:hover{background:var(--gold);color:#000}

/* ── MAIN ── */
main{max-width:1400px;margin:0 auto;padding:26px 16px}
.error{background:#2a1010;border:1px solid var(--accent);border-radius:var(--r);padding:13px;color:#f88;margin-bottom:16px}

/* ── GRID CARDURI (search/popular) ── */
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:14px}
.mc{background:var(--card);border-radius:var(--r);overflow:hidden;border:1px solid var(--border);transition:transform .2s,box-shadow .2s,border-color .2s;display:flex;flex-direction:column}
.mc:hover{transform:translateY(-4px) scale(1.02);box-shadow:0 10px 28px rgba(0,0,0,.5);border-color:var(--gold)}
.mc img{width:100%;aspect-ratio:2/3;object-fit:cover;background:#111}
.no-img{width:100%;aspect-ratio:2/3;background:#111;display:flex;align-items:center;justify-content:center;font-size:2.5rem}
.cb{padding:8px 10px;flex:1;display:flex;flex-direction:column;gap:3px}
.ct{font-size:.83rem;font-weight:700;line-height:1.3}
.cm{font-size:.73rem;color:var(--muted)}
.json-pill{display:inline-block;margin-top:5px;padding:2px 8px;background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.35);border-radius:5px;font-size:.7rem;font-weight:700;font-family:monospace;cursor:pointer;transition:all .15s;letter-spacing:.3px}
.json-pill:hover{background:#34d399;color:#000}
.btn-json-search{padding:6px 14px;background:transparent;color:#34d399;border:1.5px solid rgba(52,211,153,.4);border-radius:7px;font-size:.8rem;font-weight:700;cursor:pointer;transition:all .18s;letter-spacing:.3px}
.btn-json-search:hover{background:#34d399;color:#000}
.btn-json-dl{color:#3b82f6;border-color:#3b82f6}
.btn-json-dl:hover{background:#3b82f6;color:#fff}

/* ── PAGINA DETALII FILM ── */
.dw{display:grid;grid-template-columns:270px 1fr;gap:30px;align-items:start}
@media(max-width:680px){.dw{grid-template-columns:1fr}}
.dp{width:100%;border-radius:var(--r);box-shadow:0 8px 28px rgba(0,0,0,.6)}
.np{width:100%;aspect-ratio:2/3;background:#111;display:flex;align-items:center;justify-content:center;font-size:5rem;border-radius:var(--r)}
.dt{font-size:1.85rem;font-weight:900;line-height:1.2}
.ds{font-size:.95rem;color:var(--muted);margin-top:5px}
.rbox{display:inline-flex;align-items:center;gap:8px;background:var(--surface);border:1px solid var(--gold);border-radius:8px;padding:7px 13px;margin:13px 0}
.rv{font-size:1.75rem;font-weight:900;color:var(--gold)}
.rm{font-size:.82rem;color:var(--muted);align-self:flex-end;margin-bottom:2px}
.rvt{font-size:.75rem;color:var(--muted);border-left:1px solid var(--border);padding-left:9px}
.badges{display:flex;flex-wrap:wrap;gap:6px;margin:9px 0}
.badge{padding:3px 10px;border-radius:20px;font-size:.76rem;font-weight:600;background:var(--surface);border:1px solid var(--border)}
.bg{border-color:var(--gold);color:var(--gold)}
.bc{border-color:#4a9eff;color:#4a9eff}
.bl{border-color:#a78bfa;color:#a78bfa}
.bk{color:var(--muted);font-size:.72rem}
.dd{line-height:1.7;color:#ccc;margin:12px 0;font-size:.95rem}
.ig{display:grid;grid-template-columns:repeat(auto-fill,minmax(185px,1fr));gap:11px;margin:16px 0}
.ii{background:var(--surface);border-radius:8px;padding:10px 12px;border:1px solid var(--border)}
.il{font-size:.69rem;text-transform:uppercase;letter-spacing:.8px;color:var(--muted);margin-bottom:3px}
.iv{font-size:.9rem;font-weight:600}
.sec{margin:22px 0}
.stt{font-size:1.02rem;font-weight:700;color:var(--gold);border-bottom:1px solid var(--border);padding-bottom:6px;margin-bottom:11px}
.pl{display:flex;flex-wrap:wrap;gap:6px}
.pt{background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:5px 10px;font-size:.83rem}
.bi{border-color:#34d399;color:#34d399}
.bl-link{display:inline-flex;align-items:center;gap:5px;color:var(--gold);margin-bottom:18px;font-weight:600}
.bl-link:hover{text-decoration:underline}

/* ── DISTRIBUTIE (cast) ── */
.cs{display:flex;gap:11px;overflow-x:auto;padding-bottom:5px}
.cs::-webkit-scrollbar{height:4px}
.cs::-webkit-scrollbar-thumb{background:var(--border);border-radius:2px}
.cc{flex:0 0 110px;text-align:center;background:var(--surface);border-radius:8px;overflow:hidden;border:1px solid var(--border);transition:border-color .18s,transform .15s,box-shadow .15s;display:block}
.cc:hover{border-color:var(--gold);transform:translateY(-3px);box-shadow:0 8px 24px rgba(0,0,0,.5)}
.cc img{width:100px;height:120px;object-fit:cover;background:#111;display:block}
.cni{width:100px;height:120px;display:flex;align-items:center;justify-content:center;background:#111;font-size:2rem}
.cn{font-size:.68rem;padding:5px 4px 2px;line-height:1.3;font-weight:600}
.cchar{font-size:.62rem;padding:0 4px 4px;color:var(--muted);line-height:1.2;font-style:italic}
.cep{font-size:.6rem;padding:0 4px 5px;color:#f5c51899;line-height:1.2}

/* ── TRAILER / BUTOANE ACTIUNE ── */
.btn-trailer{display:flex;align-items:center;justify-content:center;gap:7px;width:100%;margin-top:11px;padding:11px 0;background:linear-gradient(135deg,#e50914,#b20710);color:#fff;border:none;border-radius:8px;font-size:1rem;font-weight:700;cursor:pointer;letter-spacing:.5px;transition:opacity .18s,transform .15s}
.btn-trailer:hover{opacity:.88;transform:translateY(-1px)}
.btn-extract{display:flex;align-items:center;justify-content:center;gap:6px;width:100%;margin-top:9px;padding:9px 0;background:transparent;border:1.5px solid #34d399;color:#34d399;border-radius:8px;font-size:.88rem;font-weight:700;cursor:pointer;transition:all .18s}
.btn-extract:hover{background:#34d399;color:#000}
.btn-yt-search{display:flex;align-items:center;justify-content:center;gap:6px;width:100%;margin-top:9px;padding:9px 0;background:transparent;border:1.5px solid #ff4444;color:#ff4444;border-radius:8px;font-size:.88rem;font-weight:700;cursor:pointer;transition:all .18s}
.btn-yt-search:hover{background:#ff4444;color:#fff}
/* ── SEO Button & Modal ── */
.btn-seo{display:flex;align-items:center;justify-content:center;gap:6px;width:100%;margin-top:9px;padding:9px 0;background:transparent;border:1.5px solid #a78bfa;color:#a78bfa;border-radius:8px;font-size:.88rem;font-weight:700;cursor:pointer;transition:all .18s}
.btn-seo:hover{background:#a78bfa;color:#000}
.seo-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.95);z-index:10003;flex-direction:column}
.seo-header{display:flex;align-items:center;justify-content:space-between;padding:14px 20px;border-bottom:1px solid #2a2a2a;background:#111;flex-shrink:0;gap:12px;flex-wrap:wrap}
.seo-header h4{color:#a78bfa;font-size:1rem;font-weight:800;margin:0}
.seo-tabs{display:flex;gap:6px}
.seo-tab{padding:6px 16px;border-radius:20px;border:1.5px solid #333;background:transparent;color:#888;font-size:.8rem;font-weight:700;cursor:pointer;transition:all .15s}
.seo-tab.active{background:#a78bfa;border-color:#a78bfa;color:#000}
.seo-actions{display:flex;gap:8px;flex-wrap:wrap}
.seo-copy-btn{padding:6px 14px;background:#a78bfa;color:#000;border:none;border-radius:6px;font-weight:700;cursor:pointer;font-size:.8rem}
.seo-copy-btn:hover{background:#c4b5fd}
.seo-dl-btn{padding:6px 14px;background:transparent;border:1px solid #3b82f6;color:#3b82f6;border-radius:6px;font-weight:700;cursor:pointer;font-size:.8rem}
.seo-dl-btn:hover{background:#3b82f6;color:#fff}
.seo-close-btn{padding:6px 14px;background:transparent;color:#888;border:1px solid #333;border-radius:6px;cursor:pointer;font-size:.8rem}
.seo-body{flex:1;overflow-y:auto;padding:20px;display:flex;gap:16px;flex-wrap:wrap;align-items:flex-start}
.seo-loading{display:flex;align-items:center;justify-content:center;height:200px;color:#888;font-size:1rem;width:100%}
.seo-lang-panel{display:none;width:100%}
.seo-lang-panel.active{display:block}
.seo-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(480px,1fr));gap:14px}
@media(max-width:600px){.seo-grid{grid-template-columns:1fr}}
.seo-field{background:#111;border:1px solid #1e1e1e;border-radius:10px;overflow:hidden}
.seo-field-head{display:flex;align-items:center;justify-content:space-between;padding:9px 14px;background:#161616;border-bottom:1px solid #1e1e1e}
.seo-field-label{font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.6px;color:#888}
.seo-field-len{font-size:.67rem;color:#555;font-family:monospace}
.seo-field-body{padding:11px 14px;font-size:.85rem;line-height:1.6;color:#e5e5e5;word-break:break-word}
.seo-field-body.mono{font-family:monospace;font-size:.78rem;color:#a78bfa;background:#0d0d1a;padding:10px 14px}
.seo-copy-field{background:none;border:none;color:#666;font-size:.75rem;cursor:pointer;padding:3px 7px;border-radius:4px;transition:all .12s}
.seo-copy-field:hover{background:#222;color:#a78bfa}
.seo-kw-wrap{display:flex;flex-wrap:wrap;gap:5px;padding:10px 14px}
.seo-kw{padding:3px 9px;background:#1a1a2e;color:#a78bfa;border:1px solid rgba(167,139,250,.25);border-radius:14px;font-size:.74rem;cursor:pointer;transition:background .12s}
.seo-kw:hover{background:#a78bfa;color:#000}
.seo-html-block{background:#0a0a0a;border:1px solid #1e1e1e;border-radius:8px;padding:14px;font-family:monospace;font-size:.74rem;color:#4ade80;line-height:1.8;white-space:pre-wrap;word-break:break-all;overflow:auto;max-height:320px}
.seo-schema-block{background:#0a0a0a;border:1px solid #1e1e1e;border-radius:8px;padding:14px;font-family:monospace;font-size:.74rem;color:#93c5fd;line-height:1.7;white-space:pre-wrap;word-break:break-all;overflow:auto;max-height:320px}
.seo-section-title{font-size:.8rem;font-weight:800;color:#a78bfa;text-transform:uppercase;letter-spacing:.7px;margin:18px 0 10px;padding-bottom:6px;border-bottom:1px solid #1e1e1e}
.seo-preview-box{background:linear-gradient(135deg,#0f0f1a,#1a1a2e);border:1px solid #2a2a4a;border-radius:10px;padding:14px 16px;margin-bottom:4px}
.seo-preview-title{font-size:1.05rem;font-weight:700;color:#4a9eff;margin-bottom:3px;text-decoration:underline;cursor:pointer}
.seo-preview-url{font-size:.76rem;color:#34d399;margin-bottom:5px;font-family:monospace}
.seo-preview-desc{font-size:.84rem;color:#bbb;line-height:1.5}
.seo-badge-ok{display:inline-block;padding:2px 8px;border-radius:4px;font-size:.66rem;font-weight:800;letter-spacing:.3px}
.bg-green{background:rgba(52,211,153,.2);color:#34d399;border:1px solid rgba(52,211,153,.3)}
.bg-yellow{background:rgba(251,191,36,.2);color:#fbbf24;border:1px solid rgba(251,191,36,.3)}
.bg-red{background:rgba(239,68,68,.2);color:#f87171;border:1px solid rgba(239,68,68,.3)}

/* ── EPISOADE ── */
.season-tabs{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:18px}
.season-tab{padding:8px 18px;background:var(--card);border:1.5px solid var(--border);border-radius:20px;color:var(--muted);cursor:pointer;font-size:.9rem;font-weight:600;transition:all .18s}
.season-tab:hover{border-color:var(--accent);color:var(--text)}
.season-tab.active{background:var(--accent);border-color:var(--accent);color:#fff}
.ep-count{font-size:.75rem;opacity:.75;font-weight:400}
.ep-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px}
.ep-card{background:var(--card);border:1px solid var(--border);border-radius:10px;overflow:hidden;display:flex;flex-direction:column;transition:transform .15s,border-color .15s}
.ep-card:hover{transform:translateY(-2px);border-color:#444}
.ep-img{position:relative;width:100%;aspect-ratio:16/9;overflow:hidden;background:#111}
.ep-img img{width:100%;height:100%;object-fit:cover;display:block}
.ep-rating{position:absolute;bottom:6px;right:7px;background:rgba(0,0,0,.82);color:var(--gold);font-size:.72rem;font-weight:700;padding:2px 7px;border-radius:5px}
.ep-no-img{width:100%;aspect-ratio:16/9;background:#111;display:flex;align-items:center;justify-content:center;font-size:.9rem;color:var(--muted)}
.ep-info{padding:10px 12px;flex:1}
.ep-num{font-size:.7rem;font-weight:700;color:var(--muted);margin-bottom:3px}
.ep-title{font-size:.9rem;font-weight:700;margin-bottom:4px;line-height:1.3}
.ep-date{font-size:.72rem;color:var(--muted);margin-bottom:3px}
.ep-desc{font-size:.78rem;color:#aaa;line-height:1.5;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}

/* ── FOTOGRAFII + LIGHTBOX ── */
.photo-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px;margin-top:10px}
.photo-item{position:relative;border-radius:10px;overflow:hidden;border:2px solid transparent;cursor:zoom-in;transition:border-color .2s,transform .18s;background:#111;aspect-ratio:16/9}
.photo-item:hover{border-color:var(--gold);transform:scale(1.03)}
.photo-item img{width:100%;height:100%;object-fit:cover;display:block}
.photo-overlay{position:absolute;inset:0;background:rgba(0,0,0,0);display:flex;align-items:center;justify-content:center;transition:background .18s}
.photo-item:hover .photo-overlay{background:rgba(0,0,0,.22)}
.photo-zoom-icon{opacity:0;transition:opacity .18s;color:#fff;font-size:1.8rem}
.photo-item:hover .photo-zoom-icon{opacity:1}
.lb-modal{display:none;position:fixed;inset:0;z-index:9998;background:rgba(0,0,0,.97);flex-direction:column;align-items:center;justify-content:center}
.lb-top{position:absolute;top:0;left:0;right:0;display:flex;align-items:center;justify-content:space-between;padding:14px 20px;background:linear-gradient(to bottom,rgba(0,0,0,.75),transparent)}
.lb-counter{color:#fff;font-size:.9rem;font-weight:600;opacity:.85}
.lb-close{background:rgba(255,255,255,.12);border:none;color:#fff;font-size:1.4rem;width:40px;height:40px;border-radius:50%;cursor:pointer}
.lb-stage{position:relative;display:flex;align-items:center;justify-content:center;max-width:92vw;max-height:82vh}
.lb-stage img{max-width:92vw;max-height:82vh;border-radius:8px;box-shadow:0 0 60px rgba(0,0,0,.9);object-fit:contain;display:block}
.lb-arrow{position:absolute;top:50%;transform:translateY(-50%);background:rgba(255,255,255,.13);border:1.5px solid rgba(255,255,255,.18);color:#fff;width:48px;height:48px;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:1.3rem;transition:background .15s;z-index:2}
.lb-arrow:hover{background:rgba(255,255,255,.28)}
.lb-arrow.prev{left:-66px}.lb-arrow.next{right:-66px}
.lb-bottom{position:absolute;bottom:0;left:0;right:0;display:flex;justify-content:center;gap:6px;padding:14px 16px;background:linear-gradient(to top,rgba(0,0,0,.75),transparent);overflow-x:auto}
.lb-thumb{flex-shrink:0;width:54px;height:36px;border-radius:5px;object-fit:cover;opacity:.45;cursor:pointer;border:2px solid transparent;transition:opacity .18s,border-color .18s}
.lb-thumb:hover{opacity:.8}
.lb-thumb.active{opacity:1;border-color:var(--gold)}
@media(max-width:700px){.lb-arrow.prev{left:6px}.lb-arrow.next{right:6px}}

/* ── PAGINA ACTOR ── */
.actor-hero{background:linear-gradient(135deg,#0d0d1a 0%,#1a0a2e 60%,#0d0d0d 100%);border-radius:14px;padding:28px;margin-bottom:28px;display:grid;grid-template-columns:180px 1fr;gap:26px;align-items:start;border:1px solid #2a1a4a}
@media(max-width:600px){.actor-hero{grid-template-columns:1fr}.actor-hero-photo{margin:0 auto}}
.actor-hero-photo{width:180px;height:240px;border-radius:12px;overflow:hidden;background:#111;border:3px solid #3a2a5a;flex-shrink:0}
.actor-hero-photo img{width:100%;height:100%;object-fit:cover;display:block}
.actor-hero-photo-ph{width:100%;height:100%;display:flex;align-items:center;justify-content:center;font-size:4rem;color:#444}
.actor-name{font-size:2rem;font-weight:900;color:var(--gold);line-height:1.2;margin-bottom:4px}
.actor-suffix{color:#888;font-size:.9rem;margin-bottom:10px}
.actor-role-badge{padding:4px 12px;background:rgba(245,197,24,.12);color:var(--gold);border:1px solid rgba(245,197,24,.3);border-radius:20px;font-size:.78rem;font-weight:700}
.actor-meta-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:9px;margin:16px 0}
.actor-meta-item{background:#111;border:1px solid var(--border);border-radius:8px;padding:10px 12px}
.actor-meta-label{font-size:.67rem;text-transform:uppercase;letter-spacing:.8px;color:var(--muted);margin-bottom:3px}
.actor-meta-value{font-size:.88rem;font-weight:600;color:#e5e5e5}
.actor-bio{line-height:1.75;color:#ccc;font-size:.93rem;white-space:pre-line}
/* Translate button */
.btn-translate{display:inline-flex;align-items:center;gap:6px;margin-top:10px;padding:5px 13px;background:transparent;border:1px solid #333;border-radius:6px;color:#888;font-size:.78rem;cursor:pointer;transition:all .18s}
.btn-translate:hover{border-color:var(--gold);color:var(--gold)}
.btn-translate.active{border-color:#34d399;color:#34d399}
.translated-text{margin-top:10px;line-height:1.75;color:#ccc;font-size:.93rem;white-space:pre-line;border-left:2px solid #34d399;padding-left:12px;display:none}
/* YT inline player */
.yt-player-wrap{margin:10px 0;background:#000;border-radius:8px;overflow:hidden;aspect-ratio:16/9;display:none}
.yt-player-wrap iframe{width:100%;height:100%;border:none}
.yt-video-url{display:flex;align-items:center;gap:8px;margin-top:8px;padding:8px 12px;background:#111;border-radius:6px;border:1px solid #222;display:none}
.yt-video-url input{flex:1;background:none;border:none;color:#888;font-size:.8rem;outline:none;font-family:monospace}
.yt-copy-url{padding:4px 11px;background:transparent;border:1px solid #333;border-radius:5px;color:#888;font-size:.75rem;cursor:pointer;white-space:nowrap;transition:all .15s}
.yt-copy-url:hover{border-color:var(--gold);color:var(--gold)}
.actor-trivia-item{background:#111;border-left:3px solid var(--gold);padding:10px 14px;border-radius:0 8px 8px 0;font-size:.85rem;color:#bbb;line-height:1.55;margin-bottom:8px}
.actor-trademark-badge{padding:5px 12px;background:rgba(167,139,250,.12);color:#a78bfa;border:1px solid rgba(167,139,250,.3);border-radius:20px;font-size:.8rem;font-weight:600}

/* ── FILMOGRAFIE ACTOR (tabs + grid) ── */
.film-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;align-items:center}
.film-tab{padding:8px 18px;border:1.5px solid var(--border);border-radius:20px;background:transparent;color:var(--muted);cursor:pointer;font-size:.85rem;font-weight:700;text-decoration:none;transition:all .18s}
.film-tab:hover{border-color:#555;color:#ccc}
.film-tab.active{background:var(--gold);border-color:var(--gold);color:#000}
.film-tab-count{font-size:.72rem;opacity:.75;margin-left:4px}
.film-period-btn{padding:5px 13px;border:1px solid var(--border);border-radius:20px;background:transparent;color:var(--muted);cursor:pointer;font-size:.78rem;font-weight:600;text-decoration:none;transition:all .15s}
.film-period-btn:hover{border-color:#555;color:#ccc}
.film-period-btn.active{background:rgba(167,139,250,.2);border-color:#a78bfa;color:#a78bfa}
.film-period-btn.upcoming.active{background:rgba(52,211,153,.2);border-color:#34d399;color:#34d399}
.film-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(155px,1fr));gap:15px}
.film-card{background:#111;border:1px solid var(--border);border-radius:10px;overflow:hidden;transition:border-color .18s,transform .15s,box-shadow .15s;display:block}
.film-card:hover{border-color:var(--gold);transform:translateY(-4px);box-shadow:0 10px 28px rgba(0,0,0,.6)}
.film-card-poster{width:100%;aspect-ratio:2/3;object-fit:cover;background:#1a1a1a;display:block;transition:opacity .3s}
.film-card-poster.loading{opacity:0}
.film-card-poster-ph{width:100%;aspect-ratio:2/3;background:linear-gradient(90deg,#1a1a1a 25%,#252525 50%,#1a1a1a 75%);background-size:200% 100%;animation:shimmer 1.4s infinite;display:flex;align-items:center;justify-content:center;font-size:2.2rem;color:#2a2a2a}
@keyframes shimmer{0%{background-position:200% 0}100%{background-position:-200% 0}}
.film-card-body{padding:9px 10px 12px}
.film-card-title{font-size:.83rem;font-weight:700;color:#e5e5e5;line-height:1.3;margin-bottom:4px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.film-card-role{font-size:.72rem;color:var(--gold);font-style:italic;margin-bottom:3px;display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;overflow:hidden}
.film-card-meta{font-size:.7rem;color:#666;display:flex;justify-content:space-between;align-items:center;gap:4px;flex-wrap:wrap}
.film-card-year{font-weight:700;color:#888}
.film-card-type{font-size:.63rem;background:#1e1e1e;padding:1px 5px;border-radius:3px}
.film-card-eps{font-size:.64rem;color:#a78bfa}
.film-card-rating{position:relative;float:right;background:rgba(0,0,0,.85);color:var(--gold);font-size:.7rem;font-weight:800;padding:2px 6px;border-radius:5px;margin:-28px 4px 0 0;display:block}
.film-upcoming-badge{background:rgba(52,211,153,.9);color:#000;font-size:.6rem;font-weight:800;padding:2px 6px;border-radius:4px;margin-bottom:5px;display:inline-block;letter-spacing:.4px}

/* ── MODALS (JSON, Trailer, YouTube) ── */
.extract-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.88);z-index:10000;align-items:center;justify-content:center}
.extract-box{background:#1a1a1a;border:1px solid #2a2a2a;border-radius:14px;padding:28px 26px;width:min(480px,92vw)}
.extract-box h3{font-size:1.18rem;font-weight:800;color:var(--gold);margin-bottom:6px}
.extract-box p{font-size:.88rem;color:#888;margin-bottom:22px;line-height:1.5}
.extract-opts{display:flex;flex-direction:column;gap:11px}
.extract-opt{display:flex;align-items:center;gap:14px;background:#111;border:1.5px solid #2a2a2a;border-radius:10px;padding:15px 16px;cursor:pointer;transition:border-color .18s,background .18s}
.extract-opt:hover{border-color:#34d399;background:#0d1a12}
.extract-opt-icon{font-size:1.8rem;flex-shrink:0}
.extract-opt-title{font-size:.97rem;font-weight:700;color:#e5e5e5}
.extract-opt-desc{font-size:.79rem;color:#666;margin-top:2px}
.extract-close{margin-top:16px;width:100%;padding:9px;background:transparent;border:1px solid #333;border-radius:8px;color:#666;cursor:pointer;font-size:.88rem}
.extract-close:hover{color:#e5e5e5;border-color:#555}
.json-viewer-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.95);z-index:10001;flex-direction:column}
.json-viewer-header{display:flex;align-items:center;justify-content:space-between;padding:14px 20px;border-bottom:1px solid #2a2a2a;background:#111;flex-shrink:0}
.json-viewer-header h4{color:var(--gold);font-size:1rem;font-weight:700}
.json-viewer-actions{display:flex;gap:9px}
.json-copy-btn{padding:7px 15px;background:#34d399;color:#000;border:none;border-radius:6px;font-weight:700;cursor:pointer;font-size:.83rem}
.json-close-btn{padding:7px 15px;background:transparent;color:#888;border:1px solid #333;border-radius:6px;cursor:pointer;font-size:.83rem}
.json-viewer-body{flex:1;overflow:auto;padding:20px}
.json-viewer-body pre{font-family:'Courier New',monospace;font-size:.82rem;line-height:1.6;color:#e5e5e5;white-space:pre-wrap;word-break:break-all}
.json-loading{display:flex;align-items:center;justify-content:center;height:200px;color:#888;font-size:1rem}
.search-json-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.95);z-index:10001;flex-direction:column}

/* ── HERO HOME ── */
.hero{text-align:center;padding:65px 18px;background:radial-gradient(ellipse at 50% 0%,#1a0a0a,transparent 70%)}
.ht{font-size:2.6rem;font-weight:900}
.ht .hl{color:var(--gold)}
.hs{color:var(--muted);font-size:.98rem;margin:8px 0 24px}
.hb{display:flex;justify-content:center;gap:13px}
h1{font-size:1.45rem;margin-bottom:16px;color:var(--gold)}

/* ── YT ── */
.yt-card{display:flex;gap:12px;padding:12px;background:#111;border:1px solid #222;border-radius:10px;margin-bottom:10px;cursor:pointer;transition:border-color .18s,background .18s;text-decoration:none;color:inherit}
.yt-card:hover{border-color:#ff4444;background:#1a0a0a}
.yt-thumb{position:relative;flex-shrink:0;width:140px;height:79px;border-radius:7px;overflow:hidden;background:#000}
.yt-thumb img{width:100%;height:100%;object-fit:cover;display:block}
.yt-play{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,.3)}
.yt-play svg{width:36px;height:36px;filter:drop-shadow(0 2px 6px rgba(0,0,0,.8))}
.yt-duration{position:absolute;bottom:4px;right:5px;background:rgba(0,0,0,.82);color:#fff;font-size:.68rem;font-weight:700;padding:1px 5px;border-radius:3px}
.yt-info{flex:1;min-width:0}
.yt-title{font-size:.9rem;font-weight:700;line-height:1.4;color:#e5e5e5;margin-bottom:4px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.yt-meta{font-size:.75rem;color:#666;margin-bottom:6px}
.yt-links{display:flex;gap:8px;flex-wrap:wrap}
.yt-link{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:4px;font-size:.73rem;font-weight:600;text-decoration:none}
.yt-link-watch{background:#ff4444;color:#fff}
.yt-link-embed{background:#222;color:#aaa;border:1px solid #333}
.yt-not-found{text-align:center;padding:40px 20px;color:#555;font-size:.95rem}

@keyframes spin{to{transform:rotate(360deg)}}
@media(max-width:500px){.grid{grid-template-columns:repeat(auto-fill,minmax(128px,1fr))}.dt{font-size:1.35rem}.film-grid{grid-template-columns:repeat(auto-fill,minmax(130px,1fr))}}
</style>
</head>
<body>

<header>
  <a href="<?=$scriptName?>" class="logo">🎬 Movie<span>Explorer</span></a>
  <div class="sf-wrap">
    <form class="sf" method="get" action="<?=$scriptName?>" autocomplete="off" onsubmit="hideSuggest()">
      <input type="hidden" name="mode" value="search">
      <input type="text" name="q" id="search-input" placeholder="Caută film, serial sau actor..."
             value="<?=htmlspecialchars($query)?>" autocomplete="off"
             oninput="onSearchInput(this.value)" onkeydown="onSearchKey(event)" onblur="setTimeout(hideSuggest,200)">
      <button type="submit">Caută</button>
    </form>
    <div id="suggest-box" class="suggest-box"></div>
  </div>
  <nav class="top-nav">
    <a href="<?=$scriptName?>?mode=popular" class="nav-btn<?=$mode==='popular'?' active':''?>">🔥 Populare</a>
    <a href="<?=$scriptName?>?mode=top250movies" class="nav-btn<?=$mode==='top250movies'?' active':''?>">🏆 Top 250 Filme</a>
    <a href="<?=$scriptName?>?mode=top250series" class="nav-btn<?=$mode==='top250series'?' active':''?>">📺 Top 250 Seriale</a>
    <a href="<?=$scriptName?>?mode=api" class="nav-btn<?=$mode==='api'?' active':''?>">⚡ API</a>
  </nav>
</header>

<main>
<?php if ($error): ?>
<div class="error">⚠️ <?=htmlspecialchars($error)?></div>
<?php endif; ?>

<?php // ══════════════════════════════════════════════════════════════════════
      // HOME
      // ══════════════════════════════════════════════════════════════════════ ?>
<?php if ($mode === 'home'): ?>
<div class="hero">
  <div class="ht">Descoperă <span class="hl">Filme</span> &amp; Seriale</div>
  <div class="hs">Detalii complete de pe IMDb — fără cont, fără API key</div>
  <div class="hb" style="gap:10px;flex-wrap:wrap;justify-content:center">
    <a href="<?=$scriptName?>?mode=popular" class="btn btn-red">🔥 Top Populare</a>
    <a href="<?=$scriptName?>?mode=top250movies" class="btn btn-ol">🏆 Top 250 Filme</a>
    <a href="<?=$scriptName?>?mode=top250series" class="btn btn-ol" style="border-color:#a78bfa;color:#a78bfa">📺 Top 250 Seriale</a>
  </div>
</div>

<?php // ══════════════════════════════════════════════════════════════════════
      // SEARCH RESULTS
      // ══════════════════════════════════════════════════════════════════════ ?>
<?php elseif ($mode === 'search' && !empty($searchResults)): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:16px">
  <h1 style="margin:0">🔍 "<?=htmlspecialchars($query)?>" <span style="color:var(--muted);font-size:.9rem;font-weight:400">(<?=count($searchResults)?> rezultate)</span></h1>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <button class="btn-json-search" onclick="openSearchJson('show')">👁️ JSON</button>
    <button class="btn-json-search btn-json-dl" onclick="openSearchJson('download')">💾 Download</button>
    <a href="?mode=json_search&q=<?=urlencode($query)?>" target="_blank" class="btn-json-search" style="color:#a78bfa;border-color:#a78bfa">🔗 Link</a>
  </div>
</div>
<div class="grid">
<?php foreach ($searchResults as $f): ?>
  <?php if (!empty($f['isPerson'])): ?>
  <!-- Card Actor — link direct la pagina actorului -->
  <a href="<?=$scriptName?>?mode=actor&id=<?=urlencode($f['id'])?>" class="mc" style="position:relative">
    <?php if (!empty($f['image'])): ?>
      <img src="<?=htmlspecialchars($f['image'])?>" alt="<?=htmlspecialchars($f['title'])?>" loading="lazy" style="aspect-ratio:2/3">
    <?php else: ?><div class="no-img" style="aspect-ratio:2/3">🧑</div><?php endif; ?>
    <div style="position:absolute;top:6px;left:6px;background:rgba(167,139,250,.9);color:#fff;font-size:.6rem;font-weight:800;padding:2px 7px;border-radius:4px;letter-spacing:.4px">ACTOR</div>
    <div class="cb">
      <div class="ct"><?=htmlspecialchars($f['title'])?></div>
      <?php if (!empty($f['description'])): ?><div class="cm"><?=htmlspecialchars($f['description'])?></div><?php endif; ?>
      <div style="margin-top:5px;font-size:.7rem;color:#a78bfa;font-weight:600">👤 Vezi profil →</div>
    </div>
  </a>
  <?php else: ?>
  <!-- Card Film -->
  <a href="<?=$scriptName?>?mode=details&id=<?=urlencode($f['id'])?>" class="mc">
    <?php if (!empty($f['image'])): ?>
      <img src="<?=htmlspecialchars($f['image'])?>" alt="<?=htmlspecialchars($f['title'])?>" loading="lazy">
    <?php else: ?><div class="no-img">🎬</div><?php endif; ?>
    <div class="cb">
      <div class="ct"><?=htmlspecialchars($f['title'])?></div>
      <?php if ($f['year']): ?><div class="cm"><?=htmlspecialchars($f['year'])?></div><?php endif; ?>
      <?php if ($f['type']): ?><div class="cm"><?=htmlspecialchars($f['type'])?></div><?php endif; ?>
      <div class="json-pill" onclick="event.preventDefault();openSearchJsonSingle('<?=htmlspecialchars($f['id'])?>','<?=htmlspecialchars(addslashes($f['title']))?>')">{ } JSON</div>
    </div>
  </a>
  <?php endif; ?>
<?php endforeach; ?>
</div>

<!-- Search JSON Modal -->
<div class="search-json-modal" id="search-json-modal">
  <div class="json-viewer-header">
    <h4 id="search-json-title">📄 JSON Rezultate</h4>
    <div class="json-viewer-actions">
      <button class="json-copy-btn" onclick="copySearchJson()">📋 Copiază</button>
      <button class="json-copy-btn" style="background:#3b82f6" onclick="downloadSearchJson()">💾 Download</button>
      <button class="json-close-btn" onclick="closeSearchJson()">✕ Închide</button>
    </div>
  </div>
  <div class="json-viewer-body">
    <div id="search-json-loading" class="json-loading">⏳ Se încarcă...</div>
    <pre id="search-json-content" style="display:none"></pre>
  </div>
</div>
<script>
var _sqRaw='', _sqQuery='<?=addslashes(htmlspecialchars($query))?>';
function openSearchJson(action){
  if(action==='download'){window.location.href='?mode=json_search&q=<?=urlencode($query)?>&download=1';return;}
  document.getElementById('search-json-modal').style.display='flex';
  document.body.style.overflow='hidden';
  document.getElementById('search-json-title').textContent='📄 JSON — "'+_sqQuery+'" (<?=count($searchResults)?> rezultate)';
  document.getElementById('search-json-loading').style.display='flex';
  document.getElementById('search-json-content').style.display='none';
  if(_sqRaw){document.getElementById('search-json-loading').style.display='none';document.getElementById('search-json-content').style.display='block';return;}
  fetch('?mode=json_search&q=<?=urlencode($query)?>').then(r=>r.json()).then(d=>{
    _sqRaw=JSON.stringify(d,null,2);
    document.getElementById('search-json-content').textContent=_sqRaw;
    document.getElementById('search-json-loading').style.display='none';
    document.getElementById('search-json-content').style.display='block';
  });
}
function copySearchJson(){if(!_sqRaw)return;navigator.clipboard.writeText(_sqRaw);}
function downloadSearchJson(){window.location.href='?mode=json_search&q=<?=urlencode($query)?>&download=1';}
function closeSearchJson(){document.getElementById('search-json-modal').style.display='none';document.body.style.overflow='';}
function openSearchJsonSingle(id,title){
  window.open('?mode=json&id='+id,'_blank');
}
document.addEventListener('keydown',function(e){
  if(e.key==='Escape'&&document.getElementById('search-json-modal').style.display==='flex') closeSearchJson();
});
</script>

<?php // ══════════════════════════════════════════════════════════════════════
      // POPULAR
      // ══════════════════════════════════════════════════════════════════════ ?>
<?php elseif ($mode === 'popular' && !empty($popularResults)): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:18px">
  <h1 style="margin:0">🔥 Top Populare IMDb</h1>
  <div style="display:flex;gap:8px">
    <a href="?mode=json_top&type=movies" target="_blank" class="btn-json-search">🔗 JSON</a>
    <a href="?mode=json_top&type=movies&download=1" class="btn-json-search btn-json-dl">💾 Download</a>
  </div>
</div>
<div class="grid">
<?php foreach ($popularResults as $f): ?>
  <a href="<?=$scriptName?>?mode=details&id=<?=urlencode($f['id'])?>" class="mc">
    <?php if (!empty($f['image'])): ?>
      <img src="<?=htmlspecialchars($f['image'])?>" alt="<?=htmlspecialchars($f['title'])?>" loading="lazy">
    <?php else: ?><div class="no-img">🎬</div><?php endif; ?>
    <div class="cb">
      <?php if (!empty($f['rank'])): ?><div style="font-size:.65rem;color:var(--gold);font-weight:800">#<?=$f['rank']?></div><?php endif; ?>
      <div class="ct"><?=htmlspecialchars($f['title'])?></div>
      <?php if (!empty($f['year'])): ?><div class="cm"><?=htmlspecialchars($f['year'])?></div><?php endif; ?>
      <?php if (!empty($f['rating'])): ?><div class="cr">⭐ <?=htmlspecialchars($f['rating'])?></div><?php endif; ?>
    </div>
  </a>
<?php endforeach; ?>
</div>

<?php elseif ($mode === 'top250movies' && !empty($top250Movies)): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:18px">
  <h1 style="margin:0">🏆 Top 250 Filme IMDb</h1>
  <div style="display:flex;gap:8px">
    <a href="?mode=json_top&type=movies" target="_blank" class="btn-json-search">👁️ JSON</a>
    <a href="?mode=json_top&type=movies&download=1" class="btn-json-search btn-json-dl">💾 Download</a>
  </div>
</div>
<div class="grid">
<?php foreach ($top250Movies as $f): ?>
  <a href="<?=$scriptName?>?mode=details&id=<?=urlencode($f['id'])?>" class="mc" style="position:relative">
    <?php if (!empty($f['image'])): ?>
      <img src="<?=htmlspecialchars($f['image'])?>" alt="<?=htmlspecialchars($f['title'])?>" loading="lazy">
    <?php else: ?><div class="no-img">🎬</div><?php endif; ?>
    <?php if (!empty($f['rank'])): ?><div style="position:absolute;top:6px;left:6px;background:rgba(245,197,24,.92);color:#000;font-size:.65rem;font-weight:900;padding:2px 7px;border-radius:4px">#<?=$f['rank']?></div><?php endif; ?>
    <div class="cb">
      <div class="ct"><?=htmlspecialchars($f['title'])?></div>
      <?php if (!empty($f['year'])): ?><div class="cm"><?=htmlspecialchars($f['year'])?></div><?php endif; ?>
      <?php if (!empty($f['rating'])): ?><div class="cr">⭐ <?=htmlspecialchars($f['rating'])?></div><?php endif; ?>
    </div>
  </a>
<?php endforeach; ?>
</div>

<?php elseif ($mode === 'top250series' && !empty($top250Series)): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:18px">
  <h1 style="margin:0">📺 Top 250 Seriale IMDb</h1>
  <div style="display:flex;gap:8px">
    <a href="?mode=json_top&type=series" target="_blank" class="btn-json-search">👁️ JSON</a>
    <a href="?mode=json_top&type=series&download=1" class="btn-json-search btn-json-dl">💾 Download</a>
  </div>
</div>
<div class="grid">
<?php foreach ($top250Series as $f): ?>
  <a href="<?=$scriptName?>?mode=details&id=<?=urlencode($f['id'])?>" class="mc" style="position:relative">
    <?php if (!empty($f['image'])): ?>
      <img src="<?=htmlspecialchars($f['image'])?>" alt="<?=htmlspecialchars($f['title'])?>" loading="lazy">
    <?php else: ?><div class="no-img">📺</div><?php endif; ?>
    <?php if (!empty($f['rank'])): ?><div style="position:absolute;top:6px;left:6px;background:rgba(167,139,250,.92);color:#fff;font-size:.65rem;font-weight:900;padding:2px 7px;border-radius:4px">#<?=$f['rank']?></div><?php endif; ?>
    <div class="cb">
      <div class="ct"><?=htmlspecialchars($f['title'])?></div>
      <?php if (!empty($f['year'])): ?><div class="cm"><?=htmlspecialchars($f['year'])?></div><?php endif; ?>
      <?php if (!empty($f['rating'])): ?><div class="cr">⭐ <?=htmlspecialchars($f['rating'])?></div><?php endif; ?>
    </div>
  </a>
<?php endforeach; ?>
</div>

<?php // ══════════════════════════════════════════════════════════════════════
      // PAGINA API DOCS
      // ══════════════════════════════════════════════════════════════════════ ?>
<?php elseif ($mode === 'api'): ?>
<?php
$base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
      . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'];
$endpoints = [
    [
        'title' => '🔍 Caută filme / seriale / actori',
        'method' => 'GET',
        'url' => '?mode=json_search&q={query}',
        'params' => ['q' => 'Termenul de căutare (ex: breaking bad)'],
        'example' => '?mode=json_search&q=inception',
        'desc' => 'Returnează lista de rezultate din căutarea IMDb.'
    ],
    [
        'title' => '🎬 Detalii film / serial',
        'method' => 'GET',
        'url' => '?mode=json&id={ttId}',
        'params' => ['id' => 'IMDb tt-ID (ex: tt0468569)'],
        'example' => '?mode=json&id=tt0468569',
        'desc' => 'Pagina completă cu poster, rating, distribuție, trailer.'
    ],
    [
        'title' => '👤 Profil actor',
        'method' => 'GET',
        'url' => '?mode=json_actor&id={nmId}',
        'params' => ['id' => 'IMDb nm-ID (ex: nm0000375)'],
        'example' => '?mode=json_actor&id=nm0000375',
        'desc' => 'Biografie, filmografie completă, poze actor.'
    ],
    [
        'title' => '🔥 Top Populare JSON',
        'method' => 'GET',
        'url' => '?mode=json_search&q={query}',
        'params' => ['q' => 'Interogare căutare'],
        'example' => '?mode=json_search&q=matrix',
        'desc' => 'JSON cu rezultatele căutării.'
    ],
    [
        'title' => '🏆 Top 250 Filme JSON',
        'method' => 'GET',
        'url' => '?mode=json_top&type=movies',
        'params' => ['type' => '"movies" sau "series"', 'download' => '1 pentru download fișier'],
        'example' => '?mode=json_top&type=movies',
        'desc' => 'JSON complet cu Top 250 filme IMDb. Adaugă &download=1 pentru a salva.'
    ],
    [
        'title' => '📺 Top 250 Seriale JSON',
        'method' => 'GET',
        'url' => '?mode=json_top&type=series',
        'params' => ['type' => '"series"', 'download' => '1 pentru download'],
        'example' => '?mode=json_top&type=series',
        'desc' => 'JSON complet cu Top 250 seriale IMDb.'
    ],
    [
        'title' => '🖼️ Poster proxy',
        'method' => 'GET',
        'url' => '?mode=poster&id={ttId}',
        'params' => ['id' => 'IMDb tt-ID'],
        'example' => '?mode=poster&id=tt0468569',
        'desc' => 'Returnează JSON cu URL-ul posterului filmului (bypass CORS).'
    ],
    [
        'title' => '💡 Autocomplete sugestii',
        'method' => 'GET',
        'url' => '?mode=suggest&q={query}',
        'params' => ['q' => 'Minim 2 caractere'],
        'example' => '?mode=suggest&q=break',
        'desc' => 'JSON cu max 8 sugestii pentru autocomplete (filme + actori).'
    ],
];
?>
<style>
.api-hero{background:linear-gradient(135deg,#0f0f0f 0%,#1a1a2e 100%);border:1px solid #222;border-radius:14px;padding:36px 32px;margin-bottom:28px;text-align:center}
.api-hero h1{margin:0 0 8px;font-size:2rem;background:linear-gradient(90deg,var(--gold),#f97316);-webkit-background-clip:text;-webkit-text-fill-color:transparent}
.api-hero p{color:#888;margin:0;font-size:.95rem}
.api-badge{display:inline-block;background:rgba(245,197,24,.15);border:1px solid rgba(245,197,24,.3);color:var(--gold);font-size:.7rem;font-weight:800;padding:3px 9px;border-radius:5px;letter-spacing:.05em}
.ep-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(560px,1fr));gap:16px}
.ep-card{background:#111;border:1px solid #222;border-radius:12px;overflow:hidden;transition:border-color .2s}
.ep-card:hover{border-color:#333}
.ep-head{display:flex;align-items:center;gap:12px;padding:16px 18px 12px;border-bottom:1px solid #1a1a1a}
.ep-head h3{margin:0;font-size:.95rem;color:#e5e5e5}
.ep-method{background:#1e3a5f;color:#60a5fa;font-size:.65rem;font-weight:800;padding:2px 8px;border-radius:4px;flex-shrink:0}
.ep-body{padding:16px 18px}
.ep-desc{color:#777;font-size:.82rem;margin:0 0 12px}
.ep-params{margin:0 0 12px}
.ep-params dt{color:#aaa;font-size:.75rem;font-family:monospace;display:inline}
.ep-params dd{color:#666;font-size:.75rem;display:inline;margin:0 0 0 6px}
.ep-params dl{margin:3px 0}
.ep-url{background:#0d0d0d;border:1px solid #1e1e1e;border-radius:7px;padding:10px 14px;font-family:monospace;font-size:.78rem;color:#a78bfa;word-break:break-all;margin-bottom:10px}
.ep-actions{display:flex;gap:8px;flex-wrap:wrap}
.btn-test{background:rgba(245,197,24,.1);border:1px solid rgba(245,197,24,.3);color:var(--gold);font-size:.75rem;padding:6px 14px;border-radius:6px;cursor:pointer;font-weight:700;transition:all .15s}
.btn-test:hover{background:rgba(245,197,24,.2)}
.btn-copy-url{background:#1a1a1a;border:1px solid #2a2a2a;color:#888;font-size:.75rem;padding:6px 14px;border-radius:6px;cursor:pointer;font-weight:600;transition:all .15s}
.btn-copy-url:hover{color:#ccc;border-color:#444}
.ep-result{margin-top:12px;display:none}
.ep-result pre{background:#0a0a0a;border:1px solid #1e1e1e;border-radius:7px;padding:12px;font-size:.72rem;color:#4ade80;overflow:auto;max-height:220px;margin:0;white-space:pre-wrap;word-break:break-all}
.ep-result .ep-loading{color:#666;font-size:.8rem;padding:8px 0}
@media(max-width:600px){.ep-grid{grid-template-columns:1fr}}
</style>

<div class="api-hero">
  <span class="api-badge">PUBLIC API</span>
  <h1>⚡ MovieExplorer API</h1>
  <p>Toate endpoint-urile disponibile — JSON, export, autocomplete, proxy postere</p>
</div>

<div class="ep-grid">
<?php foreach ($endpoints as $idx => $ep): ?>
<div class="ep-card">
  <div class="ep-head">
    <span class="ep-method"><?=$ep['method']?></span>
    <h3><?=$ep['title']?></h3>
  </div>
  <div class="ep-body">
    <p class="ep-desc"><?=$ep['desc']?></p>
    <div class="ep-params">
      <?php foreach ($ep['params'] as $k => $v): ?>
      <dl><dt><?=htmlspecialchars($k)?></dt><dd>— <?=htmlspecialchars($v)?></dd></dl>
      <?php endforeach; ?>
    </div>
    <div class="ep-url" id="epurl-<?=$idx?>"><?=htmlspecialchars($base . $ep['example'])?></div>
    <div class="ep-actions">
      <button class="btn-test" onclick="apiTest(<?=$idx?>)">▶ Testează</button>
      <button class="btn-copy-url" onclick="apiCopy(<?=$idx?>)">📋 Copiază URL</button>
      <a href="<?=htmlspecialchars($ep['example'])?>" target="_blank" class="btn-copy-url" style="text-decoration:none;display:inline-flex;align-items:center">🔗 Deschide</a>
    </div>
    <div class="ep-result" id="epres-<?=$idx?>">
      <div class="ep-loading" id="epload-<?=$idx?>">⏳ Se încarcă...</div>
      <pre id="eppre-<?=$idx?>" style="display:none"></pre>
    </div>
  </div>
</div>
<?php endforeach; ?>
</div>

<script>
var _epUrls = <?=json_encode(array_map(function($e){ return $e['example']; }, $endpoints))?>;
function apiTest(idx) {
  var res = document.getElementById('epres-'+idx);
  var load = document.getElementById('epload-'+idx);
  var pre  = document.getElementById('eppre-'+idx);
  res.style.display = 'block';
  load.style.display = 'block';
  pre.style.display  = 'none';
  fetch(_epUrls[idx] + '&_json=1')
    .then(function(r){ return r.text(); })
    .then(function(t){
      load.style.display = 'none';
      pre.style.display  = 'block';
      try { pre.textContent = JSON.stringify(JSON.parse(t), null, 2).slice(0, 2000) + '\n...'; }
      catch(e){ pre.textContent = t.slice(0, 1000); }
    })
    .catch(function(e){
      load.style.display = 'none';
      pre.style.display  = 'block';
      pre.textContent = 'Eroare: ' + e;
    });
}
function apiCopy(idx) {
  var url = document.getElementById('epurl-'+idx).textContent;
  navigator.clipboard.writeText(url).then(function(){
    var btn = document.querySelectorAll('.btn-copy-url')[idx*2];
    var orig = btn.textContent;
    btn.textContent = '✅ Copiat!';
    setTimeout(function(){ btn.textContent = orig; }, 1500);
  });
}
</script>

<?php // ══════════════════════════════════════════════════════════════════════
      // DETALII FILM / SERIAL
      // ══════════════════════════════════════════════════════════════════════ ?>
<?php elseif ($mode === 'details' && $movieDetails && !empty($movieDetails['title'])): ?>
<?php $f = $movieDetails; ?>
<a href="javascript:history.back()" class="bl-link">← Înapoi</a>

<div class="dw">
  <!-- Coloana stanga: poster + butoane -->
  <div>
    <?php if (!empty($f['poster'])): ?>
      <img src="<?=htmlspecialchars($f['poster'])?>" class="dp" alt="<?=htmlspecialchars($f['title'])?>">
    <?php else: ?><div class="np">🎬</div><?php endif; ?>

    <?php if (!empty($f['trailerId'])): ?>
    <button class="btn-trailer" onclick="openTrailer('<?=htmlspecialchars($f['trailerId'])?>','<?=htmlspecialchars(addslashes($f['title']))?>')">
      ▶ Trailer
    </button>
    <?php endif; ?>
    <a href="<?=htmlspecialchars($f['url'])?>" target="_blank" class="btn btn-ol" style="width:100%;justify-content:center;margin-top:9px">
      🔗 Vezi pe IMDb
    </a>
    <button class="btn-extract" onclick="openExtract('<?=htmlspecialchars($f['id'])?>','<?=htmlspecialchars(addslashes($f['title']))?>')">
      ⬇ Extract Date
    </button>
    <button class="btn-yt-search" onclick="openYtSearch('<?=htmlspecialchars($f['id'])?>','<?=htmlspecialchars(addslashes($f['title']))?>','<?=htmlspecialchars($f['year']??'')?>') ">
      ▶ Caută Trailer YouTube
    </button>
    <button class="btn-seo" onclick="openSeoModal('<?=htmlspecialchars($f['id'])?>','<?=htmlspecialchars(addslashes($f['title']))?>','movie')">
      🔍 Date SEO
    </button>
  </div>

  <!-- Coloana dreapta: informatii -->
  <div>
    <div class="dt"><?=htmlspecialchars($f['title'])?></div>
    <div class="ds">
      <?=$f['year'] ? htmlspecialchars($f['year']) : ''?>
      <?=$f['duration'] ? ' · '.htmlspecialchars($f['duration']) : ''?>
      <?=$f['certificate'] ? ' · '.htmlspecialchars($f['certificate']) : ''?>
      <?=$f['type'] ? ' · '.htmlspecialchars($f['type']) : ''?>
    </div>

    <?php if ($f['rating']): ?>
    <div class="rbox">
      <span style="font-size:1.35rem">⭐</span>
      <span class="rv"><?=htmlspecialchars($f['rating'])?></span>
      <span class="rm">/10</span>
      <?php if ($f['votes']): ?>
      <div class="rvt"><?=number_format((int)$f['votes'])?> voturi</div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($f['interests'])): ?>
    <div class="badges">
      <?php foreach ($f['interests'] as $g): ?><span class="badge bg"><?=htmlspecialchars($g)?></span><?php endforeach; ?>
    </div>
    <?php elseif (!empty($f['genres'])): ?>
    <div class="badges">
      <?php foreach ($f['genres'] as $g): ?><span class="badge bg"><?=htmlspecialchars($g)?></span><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($f['description']): ?>
    <div class="dd" id="film-desc-text"><?=htmlspecialchars($f['description'])?></div>
    <button class="btn-translate" id="btn-translate-desc" onclick="translateDesc()">🌐 Traducere română</button>
    <div class="translated-text" id="film-desc-ro"></div>
    <?php endif; ?>

    <div class="ig">
      <?php if ($f['releaseDate']): ?><div class="ii"><div class="il">📅 Lansare</div><div class="iv"><?=htmlspecialchars($f['releaseDate'])?></div></div><?php endif; ?>
      <?php if ($f['duration']): ?><div class="ii"><div class="il">⏱️ Durată</div><div class="iv"><?=htmlspecialchars($f['duration'])?></div></div><?php endif; ?>
      <?php if (!empty($f['countries'])): ?><div class="ii"><div class="il">🌍 Țară</div><div class="iv"><?=htmlspecialchars(implode(', ',$f['countries']))?></div></div><?php endif; ?>
      <?php if (!empty($f['languages'])): ?><div class="ii"><div class="il">🗣️ Limbă</div><div class="iv"><?=htmlspecialchars(implode(', ',$f['languages']))?></div></div><?php endif; ?>
      <?php if ($f['budget']): ?><div class="ii"><div class="il">💰 Buget</div><div class="iv"><?=htmlspecialchars($f['budget'])?></div></div><?php endif; ?>
      <?php if ($f['gross']): ?><div class="ii"><div class="il">💵 Box Office</div><div class="iv"><?=htmlspecialchars($f['gross'])?></div></div><?php endif; ?>
      <?php if ($f['awards']): ?><div class="ii" style="grid-column:1/-1"><div class="il">🏆 Premii</div><div class="iv"><?=htmlspecialchars($f['awards'])?></div></div><?php endif; ?>
    </div>

    <?php if (!empty($f['countries']) || !empty($f['languages'])): ?>
    <div class="badges">
      <?php foreach ($f['countries'] as $c): ?><span class="badge bc">🌍 <?=htmlspecialchars($c)?></span><?php endforeach; ?>
      <?php foreach ($f['languages'] as $l): ?><span class="badge bl">🗣️ <?=htmlspecialchars($l)?></span><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($f['keywords'])): ?>
    <div class="badges"><?php foreach ($f['keywords'] as $kw): ?><span class="badge bk">#<?=htmlspecialchars($kw)?></span><?php endforeach; ?></div>
    <?php endif; ?>
  </div>
</div>

<?php if (!empty($f['creators'])): ?>
<div class="sec"><div class="stt">🖊️ Creatori</div><div class="pl"><?php foreach ($f['creators'] as $cr): ?><span class="pt bi">🖊️ <?=htmlspecialchars($cr)?></span><?php endforeach; ?></div></div>
<?php endif; ?>
<?php if (!empty($f['directors'])): ?>
<div class="sec"><div class="stt">🎬 Regizori</div><div class="pl"><?php foreach ($f['directors'] as $d): ?><span class="pt">🎬 <?=htmlspecialchars($d)?></span><?php endforeach; ?></div></div>
<?php endif; ?>
<?php if (!empty($f['writers'])): ?>
<div class="sec"><div class="stt">✍️ Scenariști</div><div class="pl"><?php foreach ($f['writers'] as $w): ?><span class="pt">✍️ <?=htmlspecialchars($w)?></span><?php endforeach; ?></div></div>
<?php endif; ?>

<?php if (!empty($f['cast'])): ?>
<div class="sec">
  <div class="stt">🌟 Distribuție (<?=count($f['cast'])?> actori afișați)</div>
  <div class="cs">
    <?php foreach ($f['cast'] as $actor): ?>
    <?php $actorHref = !empty($actor['nmId']) ? $scriptName . '?mode=actor&id=' . urlencode($actor['nmId']) : ''; ?>
    <?php if ($actorHref): ?><a href="<?=$actorHref?>" class="cc"><?php else: ?><div class="cc"><?php endif; ?>
      <?php if (!empty($actor['image'])): ?>
        <img src="<?=htmlspecialchars($actor['image'])?>" alt="<?=htmlspecialchars($actor['name'])?>" loading="lazy">
      <?php else: ?><div class="cni">🧑</div><?php endif; ?>
      <div class="cn"><?=htmlspecialchars($actor['name'])?></div>
      <?php if (!empty($actor['character'])): ?><div class="cchar"><?=htmlspecialchars($actor['character'])?></div><?php endif; ?>
      <?php if (!empty($actor['episodes'])): ?><div class="cep">📺 <?=htmlspecialchars($actor['episodes'])?><?=$actor['years'] ? ' · '.$actor['years'] : ''?></div><?php endif; ?>
    <?php if ($actorHref): ?></a><?php else: ?></div><?php endif; ?>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($f['photos'])): ?>
<div class="sec">
  <div class="stt">📸 Fotografii (<?=count($f['photos'])?>)</div>
  <div class="photo-grid">
    <?php foreach ($f['photos'] as $i => $ph): ?>
    <?php $src = is_array($ph) ? $ph['src'] : $ph; ?>
    <div class="photo-item" onclick="openLightbox(<?=$i?>)">
      <img src="<?=htmlspecialchars($src)?>" alt="Foto <?=$i+1?>" loading="lazy">
      <div class="photo-overlay"><span class="photo-zoom-icon">🔍</span></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<div class="lb-modal" id="lb-modal" onclick="lbBgClick(event)">
  <div class="lb-top"><span class="lb-counter" id="lb-counter">1 / 1</span><button class="lb-close" onclick="closeLightbox()">✕</button></div>
  <div class="lb-stage">
    <button class="lb-arrow prev" onclick="lbMove(-1)">&#8592;</button>
    <img id="lb-img" src="" alt="" style="transition:opacity .2s">
    <button class="lb-arrow next" onclick="lbMove(1)">&#8594;</button>
  </div>
  <div class="lb-bottom" id="lb-thumbs"></div>
</div>
<script>
var _photos=[<?php foreach($f['photos'] as $ph): $src=is_array($ph)?$ph['src']:$ph; ?>'<?=addslashes($src)?>',<?php endforeach;?>];
var _lbIdx=0;
function openLightbox(idx){_lbIdx=(idx||0);document.getElementById('lb-modal').style.display='flex';document.body.style.overflow='hidden';_lbRender(true);}
function _lbRender(buildThumbs){
  var img=document.getElementById('lb-img');img.style.opacity=0;img.src=_photos[_lbIdx];img.onload=function(){img.style.opacity=1;};
  document.getElementById('lb-counter').textContent=(_lbIdx+1)+' / '+_photos.length;
  var tb=document.getElementById('lb-thumbs');
  if(buildThumbs&&!tb.children.length){_photos.forEach(function(src,i){var t=document.createElement('img');t.src=src;t.className='lb-thumb';t.alt='Foto '+(i+1);t.onclick=function(e){e.stopPropagation();_lbIdx=i;_lbRender(false);};tb.appendChild(t);});}
  document.querySelectorAll('.lb-thumb').forEach(function(t,i){t.classList.toggle('active',i===_lbIdx);});
  var active=tb.children[_lbIdx];if(active)active.scrollIntoView({behavior:'smooth',inline:'center',block:'nearest'});
}
function lbMove(dir){_lbIdx=(_lbIdx+dir+_photos.length)%_photos.length;_lbRender(false);}
function closeLightbox(){document.getElementById('lb-modal').style.display='none';document.body.style.overflow='';}
function lbBgClick(e){if(e.target.id==='lb-modal')closeLightbox();}
</script>
<?php endif; ?>

<?php if (!empty($f['seasons']) && !empty($f['episodes'])): ?>
<div class="sec" id="episodes-sec">
  <div class="stt">📺 Episoade (<?=count($f['seasons'])?> sezoane)</div>
  <div class="season-tabs" id="season-tabs">
    <?php foreach ($f['seasons'] as $sn): ?>
    <?php if (isset($f['episodes'][$sn])): ?>
    <button class="season-tab<?=$sn===$f['seasons'][0]?' active':''?>" data-sn="<?=(int)$sn?>" onclick="showSeason(<?=(int)$sn?>)">
      Sezon <?=(int)$sn?> <span class="ep-count"><?=count($f['episodes'][$sn])?> ep</span>
    </button>
    <?php endif; ?>
    <?php endforeach; ?>
  </div>
  <?php foreach ($f['seasons'] as $sn): ?>
  <?php if (!isset($f['episodes'][$sn])) continue; ?>
  <div class="ep-panel" id="ep-panel-<?=(int)$sn?>" style="<?=$sn===$f['seasons'][0]?'':'display:none'?>">
    <div class="ep-grid">
      <?php foreach ($f['episodes'][$sn] as $ep): ?>
      <div class="ep-card">
        <?php if ($ep['img']): ?>
        <div class="ep-img"><img src="<?=htmlspecialchars($ep['img'])?>" alt="<?=htmlspecialchars($ep['title'])?>" loading="lazy"><?php if ($ep['rating']): ?><div class="ep-rating">⭐ <?=htmlspecialchars($ep['rating'])?></div><?php endif; ?></div>
        <?php elseif ($ep['rating']): ?><div class="ep-no-img"><span>⭐ <?=htmlspecialchars($ep['rating'])?></span></div>
        <?php endif; ?>
        <div class="ep-info">
          <div class="ep-num">E<?=(int)$ep['num']?></div>
          <div class="ep-title"><?=htmlspecialchars($ep['title'])?></div>
          <?php if ($ep['date']): ?><div class="ep-date">📅 <?=htmlspecialchars($ep['date'])?></div><?php endif; ?>
          <?php if ($ep['desc']): ?><div class="ep-desc"><?=htmlspecialchars($ep['desc'])?></div><?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php // ══════════════════════════════════════════════════════════════════════
      // PAGINA ACTOR — Bio + Filmografie pe aceeasi pagina
      // ══════════════════════════════════════════════════════════════════════ ?>
<?php elseif ($mode === 'actor' && $actorDetails && !empty($actorDetails['name'])): ?>
<?php
$a = $actorDetails;
// Grupeaza filmele pe categorii
$filmsByCat = [];
foreach ($actorFilms as $film) {
    $filmsByCat[$film['category']][] = $film;
}
$activeCat    = $_GET['cat'] ?? (array_key_first($filmsByCat) ?? 'Actor');
$activePeriod = $_GET['period'] ?? 'all';
$showFilms    = $filmsByCat[$activeCat] ?? [];
if ($activePeriod !== 'all') {
    $showFilms = array_values(array_filter($showFilms, function($f) use ($activePeriod){ return strtolower($f['period']) === strtolower($activePeriod); }));
}
$upcomingCount = count(array_filter(isset($filmsByCat[$activeCat]) ? $filmsByCat[$activeCat] : [], function($f){ return $f['period'] === 'Upcoming'; }));
$previousCount = count(array_filter(isset($filmsByCat[$activeCat]) ? $filmsByCat[$activeCat] : [], function($f){ return $f['period'] === 'Previous'; }));
?>

<a href="javascript:history.back()" class="bl-link">← Înapoi</a>

<!-- ── HERO ACTOR ── -->
<div class="actor-hero">
  <div class="actor-hero-photo">
    <?php if (!empty($a['photo'])): ?>
      <img src="<?=htmlspecialchars($a['photo'])?>" alt="<?=htmlspecialchars($a['name'])?>" loading="lazy">
    <?php else: ?><div class="actor-hero-photo-ph">🧑</div><?php endif; ?>
  </div>
  <div>
    <div class="actor-name">
      <?=htmlspecialchars($a['name'])?>
      <?php if ($a['suffix']): ?><span style="font-size:1rem;color:#888;font-weight:400"> (<?=htmlspecialchars($a['suffix'])?>)</span><?php endif; ?>
    </div>
    <?php if (!empty($a['roles'])): ?>
    <div class="badges" style="margin-bottom:14px">
      <?php foreach ($a['roles'] as $r): ?><span class="actor-role-badge"><?=htmlspecialchars($r)?></span><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($a['born'] || $a['height'] || $a['birthName'] || $a['nickname']): ?>
    <div class="actor-meta-grid">
      <?php if ($a['born']): ?>
      <div class="actor-meta-item"><div class="actor-meta-label">🎂 Născut</div><div class="actor-meta-value"><?=htmlspecialchars($a['born'])?></div></div>
      <?php endif; ?>
      <?php if ($a['birthName']): ?>
      <div class="actor-meta-item"><div class="actor-meta-label">📛 Nume real</div><div class="actor-meta-value"><?=htmlspecialchars($a['birthName'])?></div></div>
      <?php endif; ?>
      <?php if ($a['nickname']): ?>
      <div class="actor-meta-item"><div class="actor-meta-label">🏷️ Poreclă</div><div class="actor-meta-value"><?=htmlspecialchars($a['nickname'])?></div></div>
      <?php endif; ?>
      <?php if ($a['height']): ?>
      <div class="actor-meta-item"><div class="actor-meta-label">📏 Înălțime</div><div class="actor-meta-value"><?=htmlspecialchars($a['height'])?></div></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px;align-items:center">
      <a href="<?=htmlspecialchars($a['url'])?>" target="_blank" class="btn btn-ol" style="padding:8px 16px;font-size:.85rem">🔗 IMDb</a>
      <button class="btn-extract" onclick="openActorExtract('<?=htmlspecialchars($a['nmId'])?>','<?=htmlspecialchars(addslashes($a['name']))?>')" style="margin-top:0;width:auto;padding:8px 16px;font-size:.85rem">⬇ Export JSON</button>
      <button class="btn-seo" onclick="openSeoModal('<?=htmlspecialchars($a['nmId'])?>','<?=htmlspecialchars(addslashes($a['name']))?>','actor')" style="margin-top:0;width:auto;padding:8px 16px;font-size:.85rem">🔍 Date SEO</button>
      <span style="font-size:.78rem;color:#444;align-self:center"><?=count($actorFilms)?> credite</span>
    </div>
  </div>
</div>

<!-- ── BIO ── -->
<?php if ($a['bio']): ?>
<div class="sec">
  <div class="stt">📖 Biografie</div>
  <div class="actor-bio" id="actor-bio-text"><?=htmlspecialchars($a['bio'])?></div>
  <?php if (!empty($a['bio'])): ?>
  <button class="btn-translate" id="btn-translate-bio" onclick="translateBio()">🌐 Traducere română</button>
  <div class="translated-text" id="actor-bio-ro"></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- ── TRIVIA ── -->
<?php if (!empty($a['trivia'])): ?>
<div class="sec">
  <div class="stt">💡 Trivia</div>
  <?php foreach ($a['trivia'] as $t): ?>
  <div class="actor-trivia-item"><?=htmlspecialchars($t)?></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── TRADEMARKS ── -->
<?php if (!empty($a['trademarks'])): ?>
<div class="sec">
  <div class="stt">🎭 Trademarks</div>
  <div class="badges"><?php foreach ($a['trademarks'] as $t): ?><span class="actor-trademark-badge">🎭 <?=htmlspecialchars($t)?></span><?php endforeach; ?></div>
</div>
<?php endif; ?>

<!-- ── FILMOGRAFIE ── -->
<div class="sec" id="filmografie">
  <div class="stt">🎬 Filmografie</div>

  <?php if (empty($actorFilms)): ?>
  <div style="color:#555;padding:20px 0">Nu s-au putut încărca filmele.</div>
  <?php else: ?>

  <!-- Tabs categorii (Actor / Producer / Director etc.) -->
  <div class="film-tabs">
    <?php foreach ($filmsByCat as $cat => $catFilms): ?>
    <a href="<?=$scriptName?>?mode=actor&id=<?=urlencode($a['nmId'])?>&cat=<?=urlencode($cat)?>#filmografie"
       class="film-tab <?=$cat===$activeCat?'active':''?>">
      <?=htmlspecialchars($cat)?><span class="film-tab-count"><?=count($catFilms)?></span>
    </a>
    <?php endforeach; ?>
  </div>

  <!-- Filter Upcoming / Previous -->
  <?php if ($upcomingCount > 0): ?>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;align-items:center">
    <span style="font-size:.78rem;color:#555">Perioadă:</span>
    <a href="<?=$scriptName?>?mode=actor&id=<?=urlencode($a['nmId'])?>&cat=<?=urlencode($activeCat)?>&period=all#filmografie" class="film-period-btn <?=$activePeriod==='all'?'active':''?>">Toate (<?=count($filmsByCat[$activeCat]??[])?>)</a>
    <a href="<?=$scriptName?>?mode=actor&id=<?=urlencode($a['nmId'])?>&cat=<?=urlencode($activeCat)?>&period=upcoming#filmografie" class="film-period-btn upcoming <?=$activePeriod==='upcoming'?'active':''?>">🆕 Upcoming (<?=$upcomingCount?>)</a>
    <a href="<?=$scriptName?>?mode=actor&id=<?=urlencode($a['nmId'])?>&cat=<?=urlencode($activeCat)?>&period=previous#filmografie" class="film-period-btn <?=$activePeriod==='previous'?'active':''?>">📼 Lansate (<?=$previousCount?>)</a>
  </div>
  <?php endif; ?>

  <div style="font-size:.8rem;color:#555;margin-bottom:14px"><?=count($showFilms)?> titluri afișate</div>

  <!-- Grid filme -->
  <?php if (empty($showFilms)): ?>
  <div style="color:#444;padding:30px 0;text-align:center">🎬 Niciun titlu în această categorie.</div>
  <?php else: ?>
  <div class="film-grid" id="film-grid-main">
    <?php foreach ($showFilms as $film): ?>
    <a href="<?=$scriptName?>?mode=details&id=<?=urlencode($film['ttId'])?>"
       class="film-card" data-ttid="<?=htmlspecialchars($film['ttId'])?>">
      <?php if (!empty($film['poster'])): ?>
        <img class="film-card-poster" src="<?=htmlspecialchars($film['poster'])?>"
             alt="<?=htmlspecialchars($film['title'])?>" loading="lazy">
      <?php else: ?>
        <div class="film-card-poster-ph" data-ph="1">🎬</div>
      <?php endif; ?>
      <?php if (!empty($film['rating'])): ?>
      <span class="film-card-rating" data-rating="1">⭐ <?=htmlspecialchars($film['rating'])?></span>
      <?php else: ?>
      <span class="film-card-rating" data-rating="1" style="display:none"></span>
      <?php endif; ?>
      <div class="film-card-body">
        <?php if ($film['period'] === 'Upcoming'): ?><span class="film-upcoming-badge">UPCOMING</span><?php endif; ?>
        <div class="film-card-title"><?=htmlspecialchars($film['title'])?></div>
        <?php if (!empty($film['role'])): ?><div class="film-card-role"><?=htmlspecialchars($film['role'])?></div><?php endif; ?>
        <div class="film-card-meta">
          <span class="film-card-year" data-year="<?=htmlspecialchars($film['year'])?>"><?=htmlspecialchars($film['year'])?></span>
          <span class="film-card-type" data-type="1"<?=empty($film['type'])?' style="display:none"':''?>><?=htmlspecialchars($film['type'])?></span>
          <?php if (!empty($film['episodes'])): ?><span class="film-card-eps">📺 <?=htmlspecialchars($film['episodes'])?></span><?php endif; ?>
          <?php if (!empty($film['status']) && $film['period']==='Upcoming'): ?><span style="font-size:.62rem;color:#34d399;font-weight:600"><?=htmlspecialchars($film['status'])?></span><?php endif; ?>
        </div>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
<script>
(function(){
  // Lazy load postere + metadata (an, tip) din IMDb suggest API
  // Proxy PHP local: ?mode=poster&id=tt... - evita CORS, cache 24h server-side
  var _cache = {};
  var _queue = [];
  var _running = 0;
  var MAX_CONCURRENT = 4;

  function loadMeta(card) {
    var ttid = card.getAttribute('data-ttid');
    if (!ttid || card._loaded) return;
    card._loaded = true;

    if (_cache[ttid]) { applyMeta(card, _cache[ttid]); return; }

    _queue.push({ttid: ttid, card: card});
    drain();
  }

  function drain() {
    while (_running < MAX_CONCURRENT && _queue.length) {
      var item = _queue.shift();
      _running++;
      fetchMeta(item.ttid, item.card);
    }
  }

  function fetchMeta(ttid, card) {
    // Folosim proxy-ul PHP local - evita CORS
    fetch('?mode=poster&id=' + ttid)
      .then(function(r){ return r.json(); })
      .then(function(data){
        if (!data || data.error) return;
        var meta = {
          poster: data.poster || '',
          year:   data.year   || '',
          type:   mapType(data.type || '')
        };
        _cache[ttid] = meta;
        applyMeta(card, meta);
      })
      .catch(function(){})
      .finally(function(){ _running--; drain(); });
  }

  function applyMeta(card, meta) {
    // Poster
    if (meta.poster) {
      var ph = card.querySelector('[data-ph]');
      if (ph) {
        var img = document.createElement('img');
        img.className = 'film-card-poster loading';
        img.alt = '';
        img.loading = 'lazy';
        img.src = meta.poster.replace(/_V1_.*?\.(jpg|png)/i, '_V1_QL75_UX200_.$1');
        img.onload  = function(){ this.classList.remove('loading'); };
        img.onerror = function(){ this.classList.remove('loading'); };
        ph.parentNode.replaceChild(img, ph);
      }
    }
    // An (daca era ???? sau gol)
    if (meta.year) {
      var yrEl = card.querySelector('[data-year]');
      if (yrEl && (yrEl.textContent === '????' || yrEl.textContent === '')) {
        yrEl.textContent = meta.year;
      }
    }
    // Tip
    if (meta.type) {
      var tEl = card.querySelector('[data-type]');
      if (tEl && !tEl.textContent.trim()) {
        tEl.textContent = meta.type;
        tEl.style.display = '';
      }
    }
  }

  function mapType(q) {
    if (!q) return '';
    var s = q.toLowerCase();
    if (s.indexOf('tv mini') !== -1) return 'TV Mini-Series';
    if (s.indexOf('tv series') !== -1 || s === 'tvseries') return 'TV Series';
    if (s.indexOf('tv movie') !== -1 || s === 'tvmovie') return 'TV Movie';
    if (s.indexOf('tv special') !== -1) return 'TV Special';
    if (s === 'short' || s.indexOf('short film') !== -1) return 'Short';
    if (s.indexOf('video game') !== -1) return 'Video Game';
    if (s.indexOf('video') !== -1) return 'Video';
    if (s.indexOf('documentary') !== -1) return 'Documentary';
    if (s.indexOf('podcast') !== -1) return 'Podcast';
    if (s === 'movie' || s === 'feature' || s === 'film') return 'Film';
    // IMDb returneaza "Movie" cu majuscula
    if (s === 'movie') return 'Film';
    return q; // returnam originalul daca nu stim
  }

  // IntersectionObserver: incarcare cand cardul apare in viewport
  var obs = new IntersectionObserver(function(entries){
    entries.forEach(function(e){
      if (e.isIntersecting) {
        obs.unobserve(e.target);
        loadMeta(e.target);
      }
    });
  }, {rootMargin: '300px'});

  function observeCards() {
    var cards = document.querySelectorAll('#film-grid-main .film-card[data-ttid]');
    cards.forEach(function(c){ obs.observe(c); });
  }

  // Observam cardurile initiale
  observeCards();

  // Reobservam cand se schimba filtrul (categorii/perioade)
  var grid = document.getElementById('film-grid-main');
  if (grid) {
    new MutationObserver(function(){ observeCards(); })
      .observe(grid, {childList: true, subtree: false});
  }

  // Expunem functia pt reuse dupa filtrare JS
  window._observeFilmCards = observeCards;
})();
</script>
  <?php endif; ?>
  <?php endif; // end if actorFilms ?>
</div>

<?php endif; // end mode conditions ?>

<!-- ═══════════════════════════════════════════════════════════════════════════
     MODALS GLOBALE (prezente pe toate paginile)
     ═══════════════════════════════════════════════════════════════════════════ -->

<!-- Extract Modal (Film) -->
<div class="extract-modal" id="extract-modal" onclick="if(event.target===this)closeExtract()">
  <div class="extract-box">
    <h3>⬇ Extract Date Film</h3>
    <p id="extract-subtitle">Alege cum vrei să exporti datele complete</p>
    <div class="extract-opts">
      <div class="extract-opt" onclick="doDownload()">
        <div class="extract-opt-icon">💾</div>
        <div><div class="extract-opt-title">Download JSON</div><div class="extract-opt-desc">Descarcă fișier <span id="ext-filename" style="color:#34d399;font-family:monospace"></span></div></div>
      </div>
      <div class="extract-opt" onclick="doShow()">
        <div class="extract-opt-icon">👁️</div>
        <div><div class="extract-opt-title">Afișează JSON</div><div class="extract-opt-desc">Vizualizează datele în browser</div></div>
      </div>
      <div class="extract-opt" onclick="doOpenRaw()">
        <div class="extract-opt-icon">🔗</div>
        <div><div class="extract-opt-title">Link direct JSON</div><div class="extract-opt-desc" style="color:#888;font-size:.78rem">?mode=json&id=...</div></div>
      </div>
    </div>
    <button class="extract-close" onclick="closeExtract()">✕ Închide</button>
  </div>
</div>

<!-- Extract Modal (Actor) -->
<div class="extract-modal" id="actor-extract-modal" onclick="if(event.target===this)closeActorExtract()">
  <div class="extract-box">
    <h3>⬇ Export Date Actor</h3>
    <p id="actor-extract-subtitle">Bio + filmografie completă</p>
    <div class="extract-opts">
      <div class="extract-opt" onclick="doActorDownload()">
        <div class="extract-opt-icon">💾</div>
        <div>
          <div class="extract-opt-title">Download JSON</div>
          <div class="extract-opt-desc">Descarcă fișier <span id="actor-ext-filename" style="color:#34d399;font-family:monospace"></span> — bio, filmografie completă</div>
        </div>
      </div>
      <div class="extract-opt" onclick="doActorShow()">
        <div class="extract-opt-icon">👁️</div>
        <div>
          <div class="extract-opt-title">Afișează JSON</div>
          <div class="extract-opt-desc">Vizualizează datele în browser cu syntax highlight</div>
        </div>
      </div>
      <div class="extract-opt" onclick="doActorOpenRaw()">
        <div class="extract-opt-icon">🔗</div>
        <div>
          <div class="extract-opt-title">Link direct JSON</div>
          <div class="extract-opt-desc" style="color:#888;font-size:.78rem">?mode=json_actor&id=<span id="actor-ext-id-preview"></span></div>
        </div>
      </div>
    </div>
    <button class="extract-close" onclick="closeActorExtract()">✕ Închide</button>
  </div>
</div>

<!-- JSON Viewer Modal -->
<div class="json-viewer-modal" id="json-viewer-modal">
  <div class="json-viewer-header">
    <h4 id="json-viewer-title">📄 JSON Date Film</h4>
    <div class="json-viewer-actions">
      <button class="json-copy-btn" onclick="copyJson()">📋 Copiază tot</button>
      <button class="json-copy-btn" style="background:#3b82f6" onclick="downloadFromViewer()">💾 Download</button>
      <button class="json-close-btn" onclick="closeJsonViewer()">✕ Închide</button>
    </div>
  </div>
  <div class="json-viewer-body">
    <div class="json-loading" id="json-loading">⏳ Se încarcă datele...</div>
    <pre id="json-content" style="display:none"></pre>
  </div>
</div>


<!-- SEO Modal -->
<div class="seo-modal" id="seo-modal" onclick="if(event.target===this)closeSeoModal()">
  <div class="seo-header">
    <h4 id="seo-modal-title">🔍 Date SEO</h4>
    <div class="seo-tabs">
      <button class="seo-tab active" id="seo-tab-en" onclick="switchSeoLang('en')">🇬🇧 English</button>
      <button class="seo-tab" id="seo-tab-ro" onclick="switchSeoLang('ro')">🇷🇴 Română</button>
      <button class="seo-tab" id="seo-tab-json" onclick="switchSeoLang('json')">{ } JSON</button>
    </div>
    <div class="seo-actions">
      <button class="seo-copy-btn" onclick="copySeoAll()">📋 Copiază tot</button>
      <button class="seo-dl-btn" onclick="downloadSeoJson()">💾 JSON</button>
      <button class="seo-close-btn" onclick="closeSeoModal()">✕</button>
    </div>
  </div>
  <div class="seo-body" id="seo-body">
    <div class="seo-loading" id="seo-loading">⏳ Se generează datele SEO...</div>
  </div>
</div>

<!-- YouTube Trailers Modal -->
<div id="yt-modal" onclick="if(event.target===this)closeYtModal()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.92);z-index:10002;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:#1a1a1a;border:1px solid #2a2a2a;border-radius:14px;width:min(800px,96vw);max-height:92vh;display:flex;flex-direction:column;overflow:hidden">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid #2a2a2a;flex-shrink:0">
      <div><div style="font-size:1.05rem;font-weight:800;color:#ff4444">▶ Trailers YouTube</div><div id="yt-subtitle" style="font-size:.8rem;color:#666;margin-top:2px"></div></div>
      <button onclick="closeYtModal()" style="background:rgba(255,255,255,.08);border:none;color:#fff;width:36px;height:36px;border-radius:50%;cursor:pointer;font-size:1.1rem">✕</button>
    </div>
    <!-- Inline player (ascuns initial) -->
    <div id="yt-inline-player" class="yt-player-wrap" style="margin:0;border-radius:0">
      <iframe id="yt-inline-frame" src="" allow="autoplay;fullscreen" allowfullscreen></iframe>
    </div>
    <!-- URL bar sub player -->
    <div id="yt-url-bar" class="yt-video-url">
      <input id="yt-url-input" type="text" value="" readonly onclick="this.select()">
      <button class="yt-copy-url" onclick="copyYtUrl()">📋 Copiază</button>
      <a id="yt-open-yt" href="#" target="_blank" style="padding:4px 11px;background:transparent;border:1px solid #333;border-radius:5px;color:#888;font-size:.75rem;cursor:pointer;text-decoration:none;white-space:nowrap">↗ YouTube</a>
    </div>
    <div id="yt-body" style="padding:18px 20px;overflow-y:auto;flex:1">
      <div id="yt-loading" style="display:flex;align-items:center;justify-content:center;gap:12px;padding:40px;color:#888"><span style="animation:spin 1s linear infinite;display:inline-block;font-size:1.4rem">⏳</span> Se caută...</div>
      <div id="yt-results" style="display:none"></div>
    </div>
    <div style="padding:12px 20px;border-top:1px solid #2a2a2a;display:flex;gap:10px;align-items:center;flex-shrink:0">
      <a id="yt-search-link" href="#" target="_blank" style="color:#888;font-size:.8rem;flex:1">🔗 Caută manual pe YouTube</a>
      <button onclick="closeYtModal()" style="padding:7px 16px;background:transparent;border:1px solid #333;border-radius:6px;color:#888;cursor:pointer">Închide</button>
    </div>
  </div>
</div>

<!-- Trailer Modal -->
<div id="trailer-modal" onclick="closeTrailer()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.93);z-index:9999;align-items:center;justify-content:center;flex-direction:column">
  <div style="position:relative;width:min(900px,94vw);aspect-ratio:16/9" onclick="event.stopPropagation()">
    <button onclick="closeTrailer()" style="position:absolute;top:-38px;right:0;background:none;border:none;color:#fff;font-size:1.6rem;cursor:pointer;line-height:1">✕ Închide</button>
    <iframe id="trailer-frame" src="" allowfullscreen scrolling="no" frameborder="0" allow="autoplay;fullscreen" style="width:100%;height:100%;border-radius:8px;background:#000"></iframe>
  </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════════
     JAVASCRIPT GLOBAL
     ═══════════════════════════════════════════════════════════════════════════ -->
<script>
var _extractId='', _extractTitle='', _jsonRaw='';

function openExtract(id,title){
  _extractId=id; _extractTitle=title;
  var slug=title.replace(/[^a-z0-9]+/gi,'_').toLowerCase();
  document.getElementById('ext-filename').textContent=slug+'_'+id+'.json';
  document.getElementById('extract-subtitle').textContent='"'+title+'"';
  document.getElementById('extract-modal').style.display='flex';
  document.body.style.overflow='hidden';
}
function closeExtract(){document.getElementById('extract-modal').style.display='none';document.body.style.overflow='';}
function doDownload(){var a=document.createElement('a');a.href='?mode=json&id='+_extractId+'&download=1';a.click();}
function doOpenRaw(){window.open('?mode=json&id='+_extractId,'_blank');closeExtract();}
function doShow(){
  closeExtract();
  _openJsonViewer('?mode=json&id='+_extractId, '📄 '+_extractTitle+' ('+_extractId+')', '?mode=json&id='+_extractId+'&download=1');
}

// ── Actor Export ──────────────────────────────────────────────────────────
var _actorExtractId='', _actorExtractName='';
function openActorExtract(nmId, name) {
  _actorExtractId = nmId; _actorExtractName = name;
  var slug = name.replace(/[^a-z0-9]+/gi,'_').toLowerCase();
  document.getElementById('actor-ext-filename').textContent = slug+'_'+nmId+'.json';
  document.getElementById('actor-ext-id-preview').textContent = nmId;
  document.getElementById('actor-extract-subtitle').textContent = '"'+name+'" — bio + filmografie completă';
  document.getElementById('actor-extract-modal').style.display = 'flex';
  document.body.style.overflow = 'hidden';
}
function closeActorExtract(){document.getElementById('actor-extract-modal').style.display='none';document.body.style.overflow='';}
function doActorDownload(){var a=document.createElement('a');a.href='?mode=json_actor&id='+_actorExtractId+'&download=1';a.click();}
function doActorOpenRaw(){window.open('?mode=json_actor&id='+_actorExtractId,'_blank');closeActorExtract();}
function doActorShow(){
  closeActorExtract();
  _openJsonViewer('?mode=json_actor&id='+_actorExtractId, '📄 '+_actorExtractName+' ('+_actorExtractId+')', '?mode=json_actor&id='+_actorExtractId+'&download=1');
}

// ── JSON Viewer (shared) ───────────────────────────────────────────────────
var _jsonRaw='', _jsonDownloadUrl='';
function _openJsonViewer(fetchUrl, title, downloadUrl) {
  _jsonDownloadUrl = downloadUrl;
  _jsonRaw = '';
  document.getElementById('json-viewer-modal').style.display='flex';
  document.getElementById('json-loading').style.display='flex';
  document.getElementById('json-content').style.display='none';
  document.getElementById('json-viewer-title').textContent = title;
  document.body.style.overflow='hidden';
  fetch(fetchUrl).then(r=>r.json()).then(d=>{
    _jsonRaw=JSON.stringify(d,null,2);
    var pre=document.getElementById('json-content');
    pre.innerHTML=_jsonRaw.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
      .replace(/"([^"]+)":/g,'<span style="color:#93c5fd">"$1"</span>:')
      .replace(/: "([^"]*)"/g,': <span style="color:#86efac">"$1"</span>')
      .replace(/: (\d+\.?\d*)/g,': <span style="color:#fbbf24">$1</span>')
      .replace(/: (true|false|null)/g,': <span style="color:#f87171">$1</span>');
    document.getElementById('json-loading').style.display='none';
    pre.style.display='block';
  }).catch(function(){document.getElementById('json-loading').textContent='❌ Eroare la încărcare';});
}
function copyJson(){if(!_jsonRaw)return;navigator.clipboard.writeText(_jsonRaw).then(function(){var b=document.querySelector('.json-copy-btn');var orig=b.textContent;b.textContent='✅ Copiat!';setTimeout(function(){b.textContent=orig;},2000);});}
function downloadFromViewer(){var a=document.createElement('a');a.href=_jsonDownloadUrl;a.click();}
function closeJsonViewer(){document.getElementById('json-viewer-modal').style.display='none';document.body.style.overflow='';_jsonRaw='';}

// ── Extract Film ───────────────────────────────────────────────────────────
// ── Trailer IMDb ───────────────────────────────────────────────────────────
function openTrailer(vid,title){
  document.getElementById('trailer-frame').src='https://www.imdb.com/video/imdb/'+vid+'/imdb/embed?autoplay=1';
  document.getElementById('trailer-modal').style.display='flex';
  document.body.style.overflow='hidden';
}
function closeTrailer(){document.getElementById('trailer-frame').src='';document.getElementById('trailer-modal').style.display='none';document.body.style.overflow='';}

// ── YouTube Search ─────────────────────────────────────────────────────────
var _ytId='',_ytTitle='',_ytYear='';
function openYtSearch(id,title,year){
  _ytId=id;_ytTitle=title;_ytYear=year;
  // Reset player
  var player=document.getElementById('yt-inline-player');
  var urlBar=document.getElementById('yt-url-bar');
  document.getElementById('yt-inline-frame').src='';
  player.style.display='none';
  urlBar.style.display='none';
  document.getElementById('yt-modal').style.display='flex';
  document.body.style.overflow='hidden';
  document.getElementById('yt-subtitle').textContent='"'+title+'"'+(year?' · '+year:'');
  var q=encodeURIComponent(title+(year?' '+year:'')+' official trailer');
  document.getElementById('yt-search-link').href='https://www.youtube.com/results?search_query='+q;
  document.getElementById('yt-loading').style.display='flex';
  document.getElementById('yt-results').style.display='none';
  document.getElementById('yt-results').innerHTML='';
  fetch('?mode=yt_trailers&id='+id+'&title='+encodeURIComponent(title)+'&year='+encodeURIComponent(year))
    .then(r=>r.json()).then(d=>{
      document.getElementById('yt-loading').style.display='none';
      var res=document.getElementById('yt-results');
      res.style.display='block';
      var trailers=d.trailers;
      if(!trailers||trailers==='not found'||(Array.isArray(trailers)&&!trailers.length)){
        res.innerHTML='<div class="yt-not-found"><div style="font-size:2.5rem;margin-bottom:10px">🎬</div><div>Nu s-au găsit trailers</div><a href="https://www.youtube.com/results?search_query='+q+'" target="_blank" style="color:#ff4444;font-size:.85rem;display:inline-block;margin-top:8px">Caută manual →</a></div>';
        return;
      }
      var html='';
      trailers.forEach(function(t){
        html+='<div class="yt-card" onclick="playYtInline(\''+t.videoId+'\',\''+t.url+'\')" style="cursor:pointer">'
          +'<div class="yt-thumb"><img src="'+t.thumbnail+'" alt="" loading="lazy" onerror="this.src=\'https://i.ytimg.com/vi/'+t.videoId+'/hqdefault.jpg\'">'
          +'<div class="yt-play"><svg viewBox="0 0 24 24" fill="#fff"><path d="M8 5v14l11-7z"/></svg></div>'
          +(t.duration?'<span class="yt-duration">'+t.duration+'</span>':'')+'</div>'
          +'<div class="yt-info"><div class="yt-title">'+(t.title||'Trailer')+'</div>'
          +'<div class="yt-meta">'+(t.channel?'📺 '+t.channel:'')+(t.views?' · '+t.views:'')+'</div>'
          +'<div class="yt-links">'
          +'<span class="yt-link yt-link-watch" onclick="event.stopPropagation();playYtInline(\''+t.videoId+'\',\''+t.url+'\')">▶ Redă</span>'
          +'<span class="yt-link" onclick="event.stopPropagation();window.open(\''+t.url+'\',\'_blank\')" style="color:#888">↗ YouTube</span>'
          +'<span class="yt-link yt-link-embed" onclick="event.stopPropagation();copyText(\''+t.url+'\')">🔗 Copiază</span>'
          +'</div></div></div>';
      });
      res.innerHTML=html;
    }).catch(function(){document.getElementById('yt-loading').style.display='none';document.getElementById('yt-results').style.display='block';document.getElementById('yt-results').innerHTML='<div class="yt-not-found"><div style="font-size:2rem">⚠️</div><div>Eroare la căutare</div></div>';});
}

function playYtInline(vid, url) {
  var player = document.getElementById('yt-inline-player');
  var frame  = document.getElementById('yt-inline-frame');
  var urlBar = document.getElementById('yt-url-bar');
  var input  = document.getElementById('yt-url-input');
  var openBtn= document.getElementById('yt-open-yt');
  frame.src = 'https://www.youtube.com/embed/'+vid+'?autoplay=1&rel=0';
  player.style.display = 'block';
  urlBar.style.display = 'flex';
  input.value = url || ('https://www.youtube.com/watch?v='+vid);
  openBtn.href = input.value;
  // Scroll la player
  player.scrollIntoView({behavior:'smooth', block:'nearest'});
}
function copyYtUrl(){
  var val = document.getElementById('yt-url-input').value;
  navigator.clipboard.writeText(val).then(function(){
    var b = document.querySelector('.yt-copy-url');
    b.textContent = '✅ Copiat!';
    setTimeout(function(){ b.textContent = '📋 Copiază'; }, 2000);
  });
}
function openYtEmbed(vid){playYtInline(vid,'https://www.youtube.com/watch?v='+vid);}
function copyText(text){navigator.clipboard.writeText(text).then(function(){var t=document.createElement('div');t.textContent='✅ Link copiat!';t.style.cssText='position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#34d399;color:#000;padding:9px 20px;border-radius:8px;font-weight:700;z-index:99999;font-size:.9rem';document.body.appendChild(t);setTimeout(function(){document.body.removeChild(t);},2000);});}
function closeYtModal(){
  document.getElementById('yt-inline-frame').src='';
  document.getElementById('yt-inline-player').style.display='none';
  document.getElementById('yt-url-bar').style.display='none';
  document.getElementById('yt-modal').style.display='none';
  document.body.style.overflow='';
}

// ── Translate ──────────────────────────────────────────────────────────────
function _doTranslate(sourceId, targetId, btnId) {
  var srcEl  = document.getElementById(sourceId);
  var trgEl  = document.getElementById(targetId);
  var btn    = document.getElementById(btnId);
  if (!srcEl || !trgEl || !btn) return;

  // Daca deja tradus -> toggle afisare
  if (trgEl.textContent.trim()) {
    var showing = trgEl.style.display !== 'none';
    trgEl.style.display = showing ? 'none' : 'block';
    btn.textContent = showing ? '🌐 Traducere română' : '🔼 Ascunde traducere';
    btn.classList.toggle('active', !showing);
    return;
  }

  // Prima oara: fetch traducere
  btn.textContent = '⏳ Se traduce...';
  btn.disabled = true;
  var text = srcEl.textContent || srcEl.innerText;
  fetch('?mode=translate&text='+encodeURIComponent(text)+'&lang=ro')
    .then(function(r){ return r.json(); })
    .then(function(d){
      if (d.translated) {
        trgEl.textContent = d.translated;
        trgEl.style.display = 'block';
        btn.textContent = '🔼 Ascunde traducere';
        btn.classList.add('active');
      } else {
        btn.textContent = '❌ Eroare traducere';
      }
      btn.disabled = false;
    })
    .catch(function(){
      btn.textContent = '❌ Eroare traducere';
      btn.disabled = false;
    });
}
function translateBio() { _doTranslate('actor-bio-text','actor-bio-ro','btn-translate-bio'); }
function translateDesc(){ _doTranslate('film-desc-text','film-desc-ro','btn-translate-desc'); }

// ── Autocomplete / Suggest ─────────────────────────────────────────────────
var _sgTimer=null, _sgIdx=-1, _sgItems=[];
function onSearchInput(val){
  clearTimeout(_sgTimer);
  if(val.length < 2){ hideSuggest(); return; }
  _sgTimer = setTimeout(function(){ fetchSuggest(val); }, 280);
}
function fetchSuggest(q){
  fetch('?mode=suggest&q='+encodeURIComponent(q))
    .then(function(r){ return r.json(); })
    .then(function(items){
      _sgItems = items;
      _sgIdx = -1;
      var box = document.getElementById('suggest-box');
      if(!items || !items.length){ box.className='suggest-box'; return; }
      var html='';
      items.forEach(function(it, i){
        var img = it.img
          ? '<img class="sg-img" src="'+it.img.replace(/_V1_.*?\.(jpg|png)/i,'_V1_QL75_UX50_CR0,0,50,74_.$1')+'" loading="lazy" onerror="this.style.display=\'none\'">'
          : '<div class="sg-img-ph">'+(it.isPerson?'👤':'🎬')+'</div>';
        var meta = (it.year?'<span class="sg-meta">'+it.year+'</span>':'')
                 + (it.type?'<span class="sg-type">'+it.type+'</span>':'');
        var href = it.isPerson
          ? '<?=$scriptName?>?mode=actor&id='+it.id
          : '<?=$scriptName?>?mode=details&id='+it.id;
        html += '<a class="sg-item" href="'+href+'" data-idx="'+i+'" onmousedown="event.preventDefault()">'
              + img+'<span class="sg-label">'+it.label+'</span>'+meta+'</a>';
      });
      box.innerHTML = html;
      box.className = 'suggest-box open';
    }).catch(function(){});
}
function onSearchKey(e){
  var box = document.getElementById('suggest-box');
  var items = box.querySelectorAll('.sg-item');
  if(e.key==='ArrowDown'){ e.preventDefault(); _sgIdx=Math.min(_sgIdx+1,items.length-1); _sgHighlight(items); }
  else if(e.key==='ArrowUp'){ e.preventDefault(); _sgIdx=Math.max(_sgIdx-1,-1); _sgHighlight(items); }
  else if(e.key==='Enter' && _sgIdx>=0 && items[_sgIdx]){ e.preventDefault(); items[_sgIdx].click(); }
  else if(e.key==='Escape'){ hideSuggest(); }
}
function _sgHighlight(items){
  items.forEach(function(el,i){ el.classList.toggle('focused', i===_sgIdx); });
  if(_sgIdx>=0 && _sgItems[_sgIdx]) document.getElementById('search-input').value=_sgItems[_sgIdx].label;
}
function hideSuggest(){ document.getElementById('suggest-box').className='suggest-box'; _sgIdx=-1; }
function showSeason(n){
  document.querySelectorAll('.ep-panel').forEach(function(p){p.style.display='none';});
  document.querySelectorAll('.season-tab').forEach(function(t){t.classList.remove('active');});
  var panel=document.getElementById('ep-panel-'+n);if(panel)panel.style.display='';
  document.querySelectorAll('.season-tab').forEach(function(t){if(parseInt(t.dataset.sn)===n)t.classList.add('active');});
}


// ── SEO Modal ─────────────────────────────────────────────────────────────
var _seoId = '', _seoTitle = '', _seoType = '', _seoData = null, _seoLang = 'en';

function openSeoModal(id, title, type) {
  _seoId = id; _seoTitle = title; _seoType = type; _seoData = null; _seoLang = 'en';
  var modal = document.getElementById('seo-modal');
  modal.style.display = 'flex';
  document.body.style.overflow = 'hidden';
  document.getElementById('seo-modal-title').textContent = '🔍 SEO — ' + title;
  document.getElementById('seo-body').innerHTML = '<div class="seo-loading">⏳ Se generează datele SEO...</div>';
  _seoActivateTab('en');
  fetch('?mode=json_seo&id=' + encodeURIComponent(id) + '&type=' + encodeURIComponent(type))
    .then(function(r) { return r.json(); })
    .then(function(d) { _seoData = d; _seoRender(); })
    .catch(function(e) {
      document.getElementById('seo-body').innerHTML = '<div class="seo-loading" style="color:#f87171">❌ Eroare: ' + e + '</div>';
    });
}

function closeSeoModal() {
  document.getElementById('seo-modal').style.display = 'none';
  document.body.style.overflow = '';
}

function switchSeoLang(lang) {
  _seoLang = lang;
  _seoActivateTab(lang);
  if (_seoData) _seoRender();
}

function _seoActivateTab(lang) {
  ['en', 'ro', 'json'].forEach(function(l) {
    var t = document.getElementById('seo-tab-' + l);
    if (t) t.classList.toggle('active', l === lang);
  });
}

function _seoRender() {
  if (!_seoData) return;
  var body = document.getElementById('seo-body');

  if (_seoLang === 'json') {
    var raw = JSON.stringify(_seoData, null, 2);
    var hl = raw
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"([^"]+)":/g, '<span style="color:#93c5fd">"$1"</span>:')
      .replace(/: "([^"]*)"/g, ': <span style="color:#86efac">"$1"</span>')
      .replace(/: (\d+\.?\d*)/g, ': <span style="color:#fbbf24">$1</span>');
    body.innerHTML = '<div style="width:100%"><div class="seo-schema-block" style="max-height:70vh">' + hl + '</div></div>';
    return;
  }

  var d = _seoData[_seoLang];
  if (!d) return;
  var extra = _seoData.extra || {};

  // Score bar for length
  function score(val, min, max) {
    var l = val ? val.length : 0;
    var ok = l >= min && l <= max;
    var warn = l > 0 && l < min;
    var cls = ok ? 'bg-green' : warn ? 'bg-yellow' : 'bg-red';
    var ic = ok ? '✅' : warn ? '⚠️' : '❌';
    return '<span class="seo-badge-ok ' + cls + '">' + ic + ' ' + l + ' ch</span>';
  }

  // Safe HTML escape
  function esc(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  // Field renderer — copy via data-attr to avoid any quote hell
  function fld(label, value, badge, mono) {
    if (!value) return '';
    var id = 'sf' + Math.random().toString(36).slice(2, 8);
    return '<div class="seo-field">'
      + '<div class="seo-field-head">'
      + '<span class="seo-field-label">' + label + '</span>'
      + '<span style="display:flex;gap:6px;align-items:center">'
      + (badge || '')
      + '<button class="seo-copy-field" data-copy-id="' + id + '" onclick="_seoCopyById(this)">📋</button>'
      + '</span>'
      + '</div>'
      + '<div class="seo-field-body' + (mono ? ' mono' : '') + '" id="' + id + '">' + esc(value) + '</div>'
      + '</div>';
  }

  var html = '';

  // Google preview
  html += '<div style="width:100%">'
    + '<div class="seo-section-title">👁️ Preview Google</div>'
    + '<div class="seo-preview-box">'
    + '<div class="seo-preview-url">' + esc(d.canonical_url || '') + '</div>'
    + '<div class="seo-preview-title">' + esc(d.meta_title || '') + '</div>'
    + '<div class="seo-preview-desc">' + esc(d.meta_description || '') + '</div>'
    + '</div>'
    + '</div>';

  // Fields grid
  html += '<div class="seo-grid">';
  html += fld('🏷️ Meta Title',       d.meta_title,        score(d.meta_title, 50, 60),         false);
  html += fld('📝 Meta Description', d.meta_description,  score(d.meta_description, 120, 160), false);
  html += fld('🔗 Canonical URL',    d.canonical_url,     '',                                  true);
  html += fld('🐌 Slug URL',         d.slug,              '',                                  true);
  html += fld('📘 OG Title',         d.og_title,          score(d.og_title, 40, 95),            false);
  html += fld('📘 OG Description',   d.og_description,    score(d.og_description, 100, 300),   false);
  html += fld('📘 OG Type',          d.og_type,           '',                                  true);
  html += fld('🐦 Twitter Title',    d.twitter_title,     score(d.twitter_title, 40, 70),      false);
  html += fld('🐦 Twitter Desc',     d.twitter_description, score(d.twitter_description, 100, 200), false);
  html += '</div>';

  // Keywords
  var kwHtml = '<div style="width:100%">'
    + '<div class="seo-section-title">🔑 Keywords</div>'
    + '<div class="seo-field">'
    + '<div class="seo-field-head">'
    + '<span class="seo-field-label">Keywords (click = copiază)</span>'
    + '<button class="seo-copy-field" id="kw-all-btn" onclick="_seoCopyText(document.getElementById(\'kw-all-val\').textContent)">📋 Copiază toate</button>'
    + '</div>'
    + '<span id="kw-all-val" style="display:none">' + esc(d.meta_keywords || '') + '</span>'
    + '<div class="seo-kw-wrap">';
  (d.keywords_array || []).forEach(function(kw) {
    kwHtml += '<span class="seo-kw" data-kw="' + esc(kw) + '" onclick="_seoCopyKw(this)">' + esc(kw) + '</span>';
  });
  kwHtml += '</div></div></div>';
  html += kwHtml;

  // Image
  var imgUrl = d.og_image || _seoData.poster || _seoData.photo || '';
  if (imgUrl) {
    html += '<div style="width:100%">'
      + '<div class="seo-section-title">🖼️ OG Image</div>'
      + fld('URL Imagine', imgUrl, '', true)
      + '<div style="padding:4px 14px 14px">'
      + '<img src="' + esc(imgUrl) + '" style="max-height:120px;border-radius:6px;border:1px solid #222" onerror="this.style.display=\'none\'">'
      + '</div></div>';
  }

  // HTML tags
  var htId = 'seo-ht-' + Date.now();
  html += '<div style="width:100%">'
    + '<div class="seo-section-title">💻 HTML Meta Tags — copiază în &lt;head&gt;</div>'
    + '<div class="seo-field">'
    + '<div class="seo-field-head">'
    + '<span class="seo-field-label">Tags gata de folosit</span>'
    + '<button class="seo-copy-field" onclick="_seoCopyText(document.getElementById(\'' + htId + '\').textContent)">📋 Copiază tot</button>'
    + '</div>'
    + '<pre class="seo-html-block" id="' + htId + '">' + esc(d.html_tags || '') + '</pre>'
    + '</div></div>';

  // Schema.org
  var schemaStr = JSON.stringify(d.schema_org || {}, null, 2);
  var schemaFull = '<script type="application/ld+json">\n' + schemaStr + '\n<\/script>';
  var scId = 'seo-sc-' + Date.now();
  html += '<div style="width:100%">'
    + '<div class="seo-section-title">📋 Schema.org JSON-LD</div>'
    + '<div class="seo-field">'
    + '<div class="seo-field-head">'
    + '<span class="seo-field-label">Structured Data — copiază în &lt;script type="application/ld+json"&gt;</span>'
    + '<button class="seo-copy-field" onclick="_seoCopyText(document.getElementById(\'' + scId + '\').textContent)">📋 Copiază</button>'
    + '</div>'
    + '<pre class="seo-schema-block" id="' + scId + '">' + esc(schemaFull) + '</pre>'
    + '</div></div>';

  // Extra info
  var extraMap = {
    'rating':       '⭐ Rating',
    'votes':        '🗳️ Voturi',
    'genres':       '🎭 Genuri',
    'directors':    '🎬 Regizori',
    'top_cast':     '🌟 Cast top',
    'duration':     '⏱️ Durată',
    'certificate':  '🔞 Certificat',
    'release_date': '📅 Lansare',
    'countries':    '🌍 Țări',
    'languages':    '🗣️ Limbi',
    'awards':       '🏆 Premii EN',
    'awards_ro':    '🏆 Premii RO',
    'budget':       '💰 Buget',
    'gross':        '💵 Box Office',
    'born':         '🎂 Născut',
    'birth_name':   '📛 Nume real',
    'height':       '📏 Înălțime',
    'roles':        '🎭 Roluri',
    'known_for':    '⭐ Cunoscut din'
  };
  var extraHtml = '';
  Object.keys(extraMap).forEach(function(k) {
    var v = extra[k];
    if (!v || (Array.isArray(v) && !v.length)) return;
    var val = Array.isArray(v) ? v.join(', ') : String(v);
    if (val) extraHtml += fld(extraMap[k], val, '', false);
  });
  if (extraHtml) {
    html += '<div style="width:100%">'
      + '<div class="seo-section-title">ℹ️ Date suplimentare</div>'
      + '<div class="seo-grid">' + extraHtml + '</div>'
      + '</div>';
  }

  body.innerHTML = html;
}

// Copy helpers — no inline eval, use data attributes
function _seoCopyById(btn) {
  var id = btn.getAttribute('data-copy-id');
  var el = document.getElementById(id);
  if (el) _seoCopyText(el.textContent);
}
function _seoCopyKw(el) {
  _seoCopyText(el.getAttribute('data-kw'));
}
function _seoCopyText(text) {
  navigator.clipboard.writeText(text || '').then(function() {
    var t = document.createElement('div');
    t.textContent = '✅ Copiat!';
    t.style.cssText = 'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#a78bfa;color:#000;padding:8px 20px;border-radius:8px;font-weight:700;z-index:99999;font-size:.88rem;pointer-events:none';
    document.body.appendChild(t);
    setTimeout(function() { if (t.parentNode) t.parentNode.removeChild(t); }, 1600);
  });
}

function copySeoAll() {
  if (!_seoData) return;
  var text;
  if (_seoLang === 'json') {
    text = JSON.stringify(_seoData, null, 2);
  } else {
    var d = _seoData[_seoLang] || {};
    text = [
      '=== META TAGS ===',
      'Title: '       + (d.meta_title        || ''),
      'Description: ' + (d.meta_description  || ''),
      'Keywords: '    + (d.meta_keywords      || ''),
      'Canonical: '   + (d.canonical_url      || ''),
      'Slug: '        + (d.slug               || ''),
      '',
      '=== OPEN GRAPH ===',
      'OG Title: '       + (d.og_title        || ''),
      'OG Description: ' + (d.og_description  || ''),
      'OG Type: '        + (d.og_type         || ''),
      'OG Image: '       + (d.og_image        || ''),
      '',
      '=== TWITTER ===',
      'Twitter Title: ' + (d.twitter_title       || ''),
      'Twitter Desc: '  + (d.twitter_description || ''),
      '',
      '=== HTML TAGS ===',
      (d.html_tags || ''),
      '',
      '=== SCHEMA.ORG ===',
      JSON.stringify(d.schema_org || {}, null, 2)
    ].join('\n');
  }
  _seoCopyText(text);
  var b = document.querySelector('.seo-copy-btn');
  if (b) { b.textContent = '✅ Copiat!'; setTimeout(function() { b.textContent = '📋 Copiează tot'; }, 2000); }
}

function downloadSeoJson() {
  if (!_seoData) return;
  var blob = new Blob([JSON.stringify(_seoData, null, 2)], { type: 'application/json' });
  var a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'seo_' + _seoId + '.json';
  a.click();
}

// ── ESC key ────────────────────────────────────────────────────────────────
document.addEventListener('keydown',function(e){
  if(e.key!=='Escape') return;
  closeTrailer();
  closeYtModal();
  closeExtract();
  closeActorExtract();
  closeJsonViewer();
  closeSeoModal();
  if(typeof closeLightbox==='function') closeLightbox();
});
</script>

</main>
</body>
</html>
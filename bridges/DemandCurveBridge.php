<?php
/**
 * Demand Curve Bridge
 * Fetches Frontier newsletter articles from demandcurve.com, whose native
 * RSS feed (formerly at /blog/rss.xml) was removed when the site moved
 * its archive to /frontier-newsletters and articles to /newsletters/*.
 */
class DemandCurveBridge extends BridgeAbstract
{
    const NAME = 'Demand Curve';
    const URI = 'https://www.demandcurve.com';
    const DESCRIPTION = 'Returns Frontier newsletter articles from Demand Curve';
    const MAINTAINER = 'Curator Bot';
    const CACHE_TIMEOUT = 3600; // 1 hour

    public function collectData()
    {
        // Fetch the newsletter archive listing page
        $html = getSimpleHTMLDOM(self::URI . '/frontier-newsletters');

        // Find all article links - they follow the pattern /newsletters/[slug]
        $links = $html->find('a[href*="/newsletters/"]');

        // Collect unique, ordered post URLs (listing page is newest-first)
        $postUrls = [];
        foreach ($links as $link) {
            $url = $link->href;

            if (preg_match('#/newsletters/[a-zA-Z0-9-]+/?$#', $url) && !in_array($url, $postUrls)) {
                $postUrls[] = $url;
            }
        }

        // Only the last 7 days of content is needed (weekly newsletter),
        // so fetching the 2 most recent articles is enough
        $postUrls = array_slice($postUrls, 0, 2);

        $articles = [];
        $position = count($postUrls);

        // Fetch each article page to get details
        foreach ($postUrls as $postUrl) {
            $fullUrl = (strpos($postUrl, 'http') === 0) ? $postUrl : self::URI . $postUrl;

            try {
                $articleHtml = getSimpleHTMLDOM($fullUrl);

                $item = [];
                $item['uri'] = $fullUrl;

                // Extract data from JSON-LD structured data (primary source)
                $scripts = $articleHtml->find('script[type="application/ld+json"]');
                $jsonData = null;

                foreach ($scripts as $script) {
                    $data = json_decode($script->innertext, true);
                    if ($data && isset($data['@type']) && $data['@type'] === 'Article') {
                        $jsonData = $data;
                        break;
                    }
                }

                // Extract title
                if ($jsonData && isset($jsonData['headline'])) {
                    $item['title'] = $jsonData['headline'];
                } else {
                    $titleMeta = $articleHtml->find('meta[property="og:title"]', 0);
                    if ($titleMeta) {
                        $item['title'] = $titleMeta->content;
                    } else {
                        $h1 = $articleHtml->find('h1', 0);
                        $item['title'] = $h1 ? trim($h1->plaintext) : 'Demand Curve Newsletter';
                    }
                }

                // Extract description
                if ($jsonData && isset($jsonData['description'])) {
                    $item['content'] = $jsonData['description'];
                } else {
                    $descMeta = $articleHtml->find('meta[property="og:description"]', 0);
                    if ($descMeta) {
                        $item['content'] = $descMeta->content;
                    } else {
                        $descMetaTag = $articleHtml->find('meta[name="description"]', 0);
                        $item['content'] = $descMetaTag ? $descMetaTag->content : '';
                    }
                }

                // Extract publication date; fall back to listing order if missing
                // so the feed still populates on pages without date metadata
                if ($jsonData && isset($jsonData['datePublished'])) {
                    $item['timestamp'] = strtotime($jsonData['datePublished']);
                } else {
                    $item['timestamp'] = time() - ($position * 60);
                }

                // Extract author if available
                if ($jsonData && isset($jsonData['author']['name'])) {
                    $item['author'] = $jsonData['author']['name'];
                }

                // Extract image if available
                if ($jsonData && isset($jsonData['image']['url'])) {
                    $item['enclosures'] = [$jsonData['image']['url']];
                } else {
                    $imageMeta = $articleHtml->find('meta[property="og:image"]', 0);
                    if ($imageMeta && isset($imageMeta->content)) {
                        $item['enclosures'] = [$imageMeta->content];
                    }
                }

                $articles[] = $item;
            } catch (Exception $e) {
                // Skip articles that fail to load
            }

            $position--;
        }

        // Sort articles by timestamp (newest first)
        usort($articles, function ($a, $b) {
            return $b['timestamp'] - $a['timestamp'];
        });

        $this->items = $articles;
    }

    public function getURI()
    {
        return self::URI;
    }

    public function getName()
    {
        return self::NAME;
    }
}

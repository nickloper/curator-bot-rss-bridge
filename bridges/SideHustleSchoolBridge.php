<?php
/**
 * Side Hustle School Bridge
 * Fetches podcast episode case studies from sidehustleschool.com
 */
class SideHustleSchoolBridge extends BridgeAbstract
{
    const NAME = 'Side Hustle School';
    const URI = 'https://sidehustleschool.com';
    const DESCRIPTION = 'Returns business case study episodes from Side Hustle School podcast';
    const MAINTAINER = 'Curator Bot';
    const CACHE_TIMEOUT = 3600; // 1 hour

    const PARAMETERS = [
        [
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => 10,
                'required' => false
            ]
        ]
    ];

    public function collectData()
    {
        $limit = $this->getInput('limit') ?? 10;

        // Scrape episodes directly from the podcasts page
        $html = getSimpleHTMLDOM(self::URI . '/podcasts/');

        // Find episode links (format: /episode/NUMBER/)
        $links = $html->find('a[href*="/episode/"]');

        $episodes = [];
        foreach ($links as $link) {
            $href = $link->href;

            // Extract episode number from URL
            if (preg_match('#/episode/(\d+)/?#', $href, $matches)) {
                $episodeNumber = $matches[1];

                // Avoid duplicates
                if (!isset($episodes[$episodeNumber])) {
                    $episodes[$episodeNumber] = [
                        'number' => $episodeNumber,
                        'url' => self::URI . '/episode/' . $episodeNumber . '/'
                    ];
                }

                // Stop once we have enough episodes
                if (count($episodes) >= $limit * 2) {
                    break;
                }
            }
        }

        // Sort by episode number (newest first) and limit
        krsort($episodes);
        $episodes = array_slice($episodes, 0, $limit);

        // Fetch detailed content from each episode page
        foreach ($episodes as $episode) {
            $item = [];
            $episodeUrl = $episode['url'];
            $item['uri'] = $episodeUrl;

            try {
                $html = getSimpleHTMLDOM($episodeUrl);

                // Extract title
                $titleMeta = $html->find('meta[property="og:title"]', 0);
                if ($titleMeta) {
                    $item['title'] = $titleMeta->content;
                } else {
                    $h1 = $html->find('h1', 0);
                    $item['title'] = $h1 ? trim($h1->plaintext) : 'Episode ' . $episode['number'];
                }

                // Extract publication date from meta tags
                $dateMeta = $html->find('meta[property="article:published_time"]', 0);
                if ($dateMeta) {
                    $item['timestamp'] = strtotime($dateMeta->content);
                } else {
                    // Use current time as fallback
                    $item['timestamp'] = time();
                }

                // Extract detailed content from the page
                $content = $this->extractEpisodeContent($html);
                $item['content'] = $content;

                // Extract author
                $authorMeta = $html->find('meta[name="author"]', 0);
                if ($authorMeta) {
                    $item['author'] = $authorMeta->content;
                } else {
                    $item['author'] = 'Chris Guillebeau';
                }

                // Extract image if available
                $imageMeta = $html->find('meta[property="og:image"]', 0);
                if ($imageMeta && isset($imageMeta->content)) {
                    $item['enclosures'] = [$imageMeta->content];
                }

                $this->items[] = $item;
            } catch (Exception $e) {
                // Skip episodes that fail to load
                continue;
            }
        }
    }

    /**
     * Extract rich content from episode page
     */
    private function extractEpisodeContent($html)
    {
        $contentParts = [];

        // Find the article tag which contains episode content
        $article = $html->find('article', 0);

        if ($article) {
            // Get all paragraphs from article
            $paragraphs = $article->find('p');

            // Skip patterns that indicate navigation, CTAs, or boilerplate
            $skipPatterns = [
                '/subscribe now/i',
                '/download/i',
                '/episode \d+/i',
                '/ep \d+/i',
                '/get a free/i',
                '/five-part email/i',
                '/tutorial/i'
            ];

            foreach ($paragraphs as $p) {
                $text = trim($p->plaintext);

                // Skip short paragraphs and navigation elements
                if (strlen($text) < 50) {
                    continue;
                }

                // Skip paragraphs matching CTA/navigation patterns
                $skip = false;
                foreach ($skipPatterns as $pattern) {
                    if (preg_match($pattern, $text)) {
                        $skip = true;
                        break;
                    }
                }

                if (!$skip) {
                    $contentParts[] = $text;
                }
            }

            // Get any list items (key points, takeaways)
            $listItems = $article->find('li');
            if (count($listItems) > 0) {
                $keyPoints = [];
                foreach ($listItems as $li) {
                    $text = trim($li->plaintext);
                    if (!empty($text) && strlen($text) > 15) {
                        $keyPoints[] = "• " . $text;
                    }
                }
                if (!empty($keyPoints)) {
                    $contentParts[] = "\n<strong>Key Points:</strong>\n" . implode("\n", $keyPoints);
                }
            }

            // Get section headings (h2, h3)
            $headings = $article->find('h2, h3');
            foreach ($headings as $heading) {
                $text = trim($heading->plaintext);
                if (!empty($text) && strlen($text) < 100) {
                    // Insert headings between paragraphs where they appear
                    $contentParts[] = "<strong>" . $text . "</strong>";
                }
            }
        }

        // If no content found in article, try meta description as fallback
        if (empty($contentParts)) {
            $descMeta = $html->find('meta[property="og:description"]', 0);
            if ($descMeta) {
                $contentParts[] = $descMeta->content;
            } else {
                $descMetaTag = $html->find('meta[name="description"]', 0);
                if ($descMetaTag) {
                    $contentParts[] = $descMetaTag->content;
                }
            }
        }

        // Combine all content parts
        $content = implode("\n\n", $contentParts);

        // Clean up excessive whitespace
        $content = preg_replace('/\n{3,}/', "\n\n", $content);
        $content = trim($content);

        return $content;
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

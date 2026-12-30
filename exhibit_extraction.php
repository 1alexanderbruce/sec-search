<?php
/**
 * HTML Exhibit Extraction
 * Downloads and extracts linked HTML exhibits from SEC filings
 */

function find_html_exhibits($html_content, $base_url) {
    /**
     * Find linked HTML/HTM documents (exhibits) in the filing
     *
     * @param string $html_content HTML content of main filing
     * @param string $base_url Base URL for constructing full URLs
     * @return array Array of exhibit URLs
     */
    $exhibits = [];

    // Parse HTML
    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Find all links to HTML/HTM files
    $links = $xpath->query('//a[@href]');

    foreach ($links as $link) {
        $href = $link->getAttribute('href');

        // "/ix?doc=..." is the inline-XBRL viewer link to the main document, which is extracted separately: not an exhibit
        if (strpos($href, '/ix?doc=') !== false) {
            continue;
        }

        // Check if it's an HTML/HTM file (but not the current index)
        if (preg_match('/\.(htm|html)$/i', $href) &&
            stripos($href, 'index') === false) {

            // Get link text for context
            $link_text = trim($link->textContent);

            // Construct full URL
            $full_url = construct_exhibit_url($base_url, $href);

            // Check if it looks like an exhibit
            if (is_exhibit_link($href, $link_text)) {
                $exhibits[] = [
                    'url' => $full_url,
                    'href' => $href,
                    'text' => $link_text,
                    'type' => determine_exhibit_type_html($href, $link_text)
                ];
            }
        }
    }

    // Remove duplicates
    $unique_exhibits = [];
    $seen_urls = [];

    foreach ($exhibits as $exhibit) {
        if (!in_array($exhibit['url'], $seen_urls)) {
            $unique_exhibits[] = $exhibit;
            $seen_urls[] = $exhibit['url'];
        }
    }

    return $unique_exhibits;
}

function construct_exhibit_url($base_url, $href) {
    /**
     * Construct full URL from base URL and href
     */
    // Already absolute
    if (preg_match('/^https?:\/\//', $href)) {
        return $href;
    }

    // Absolute path from SEC
    if (strpos($href, '/') === 0) {
        return 'https://www.sec.gov' . $href;
    }

    // Relative path
    $base_parts = parse_url($base_url);
    $base_path = dirname($base_parts['path']);

    return $base_parts['scheme'] . '://' . $base_parts['host'] . $base_path . '/' . $href;
}

function is_exhibit_link($href, $link_text) {
    /**
     * Determine if a link is likely an exhibit document
     */
    // Check href patterns
    if (preg_match('/(ex|exhibit|earnings|presentation|press)/i', $href)) {
        return true;
    }

    // Check link text
    if (preg_match('/(exhibit|ex\s+\d|99\.|earnings|presentation|press release)/i', $link_text)) {
        return true;
    }

    // Exclude navigation/utility links
    if (preg_match('/(table|contents|back|home|search)/i', $link_text)) {
        return false;
    }

    // If href looks like a document filename (not navigation)
    if (preg_match('/[a-z0-9\-_]{10,}\.(htm|html)$/i', $href)) {
        return true;
    }

    return false;
}

function determine_exhibit_type_html($href, $link_text) {
    /**
     * Determine type of HTML exhibit
     */
    $combined = strtolower($href . ' ' . $link_text);

    if (preg_match('/earnings|results|performance/', $combined)) {
        return 'earnings';
    }

    if (preg_match('/presentation|slides/', $combined)) {
        return 'presentation';
    }

    if (preg_match('/press.?release/', $combined)) {
        return 'press_release';
    }

    if (preg_match('/ex.?99/', $combined)) {
        return 'exhibit_99';
    }

    return 'exhibit';
}

function extract_html_exhibits($html_content, $filing_url, $options = []) {
    /**
     * Extract text from HTML exhibits
     *
     * @param string $html_content Main filing HTML
     * @param string $filing_url URL of main filing
     * @param array $options Configuration
     * @return string Combined exhibit text
     */
    $debug_log = DATA_DIR . '/debug.log';

    // Default options
    $defaults = [
        'max_exhibits' => 10,
        'prioritize_earnings' => true,
    ];
    $options = array_merge($defaults, $options);

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Finding HTML exhibits...\n", FILE_APPEND);

    // Find exhibits
    $exhibits = find_html_exhibits($html_content, $filing_url);

    if (empty($exhibits)) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   No HTML exhibits found\n", FILE_APPEND);
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Found " . count($exhibits) . " HTML exhibits\n", FILE_APPEND);

    // Prioritize earnings/presentation exhibits
    if ($options['prioritize_earnings']) {
        usort($exhibits, function($a, $b) {
            $priority = ['earnings' => 1, 'presentation' => 2, 'exhibit_99' => 3, 'press_release' => 4, 'exhibit' => 5];
            $a_pri = $priority[$a['type']] ?? 10;
            $b_pri = $priority[$b['type']] ?? 10;
            return $a_pri - $b_pri;
        });
    }

    // Limit number
    $exhibits = array_slice($exhibits, 0, $options['max_exhibits']);

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Processing " . count($exhibits) . " exhibits\n", FILE_APPEND);

    // Extract text from each
    $exhibit_texts = [];
    $count = 0;

    foreach ($exhibits as $exhibit) {
        $count++;
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   [$count/" . count($exhibits) . "] Downloading: {$exhibit['href']}\n", FILE_APPEND);

        try {
            // Download exhibit
            $response = make_request($exhibit['url']);

            if ($response['code'] !== 200) {
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   WARNING: HTTP {$response['code']}\n", FILE_APPEND);
                continue;
            }

            $exhibit_html = $response['body'];
            $exhibit_size = strlen($exhibit_html);

            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloaded " . number_format($exhibit_size) . " bytes\n", FILE_APPEND);

            // Extract text (simplified - just get text content)
            $dom = new DOMDocument();
            @$dom->loadHTML($exhibit_html, LIBXML_NOERROR | LIBXML_NOWARNING);

            // Remove scripts and styles
            $xpath = new DOMXPath($dom);
            foreach ($xpath->query('//script | //style') as $node) {
                $node->parentNode->removeChild($node);
            }

            // Extract image alt text and nearby captions
            $image_descriptions = [];
            foreach ($xpath->query('//img') as $img) {
                $alt = $img->getAttribute('alt');
                $src = $img->getAttribute('src');

                if (!empty($alt) || !empty($src)) {
                    $desc = "Image: " . basename($src);
                    if (!empty($alt)) {
                        $desc .= " (Alt: $alt)";
                    }

                    // Look for nearby text (sibling or parent text)
                    $parent = $img->parentNode;
                    if ($parent) {
                        $siblings_text = [];
                        foreach ($parent->childNodes as $sibling) {
                            if ($sibling->nodeType === XML_TEXT_NODE) {
                                $t = trim($sibling->textContent);
                                if (!empty($t) && strlen($t) > 10) {
                                    $siblings_text[] = $t;
                                }
                            }
                        }
                        if (!empty($siblings_text)) {
                            $desc .= " - Context: " . implode('; ', $siblings_text);
                        }
                    }

                    $image_descriptions[] = $desc;
                }
            }

            $text = $dom->textContent;

            // Add image descriptions
            if (!empty($image_descriptions)) {
                $text .= "\n\n[IMAGE DESCRIPTIONS]\n" . implode("\n", $image_descriptions);
            }

            // Clean up
            $lines = explode("\n", $text);
            $cleaned_lines = [];
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line) && strlen($line) > 2) {
                    $cleaned_lines[] = $line;
                }
            }
            $cleaned_text = implode("\n", $cleaned_lines);

            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracted " . number_format(strlen($cleaned_text)) . " bytes of text\n", FILE_APPEND);

            // Format exhibit section
            $exhibit_section = [];
            $exhibit_section[] = "\n" . str_repeat("=", 80);
            $exhibit_section[] = "HTML EXHIBIT: {$exhibit['text']}";
            $exhibit_section[] = "Type: {$exhibit['type']}";
            $exhibit_section[] = "File: {$exhibit['href']}";
            $exhibit_section[] = str_repeat("-", 80);
            $exhibit_section[] = $cleaned_text;
            $exhibit_section[] = str_repeat("=", 80);

            $exhibit_texts[] = implode("\n", $exhibit_section);

            // Rate limiting
            usleep(200000); // 200ms

        } catch (Exception $e) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ERROR: {$e->getMessage()}\n", FILE_APPEND);
        }
    }

    if (empty($exhibit_texts)) {
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Successfully extracted " . count($exhibit_texts) . " exhibits\n", FILE_APPEND);

    $header = "\nHTML EXHIBITS:\n" . str_repeat("=", 80) . "\n";
    return $header . implode("\n\n", $exhibit_texts);
}

<?php
/**
 * Multimodal image analysis using a vision-capable model
 * Extracts data and descriptions from charts, graphs, and infographics
 */

function analyze_image_with_vision($image_url, $prompt = null, $context = '') {
    /**
     * Analyze an image using a vision-capable model
     *
     * @param string $image_url URL to the image
     * @param string $prompt Custom prompt (optional)
     * @param string $context Additional context about the image
     * @return array ['success' => bool, 'analysis' => string, 'error' => string]
     */

    $debug_log = DATA_DIR . '/debug.log';

    try {
        // Step 1: Download image
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloading image: $image_url\n", FILE_APPEND);

        $response = make_request($image_url);

        if ($response['code'] !== 200) {
            throw new Exception("Failed to download image: HTTP {$response['code']}");
        }

        $image_data = $response['body'];
        $image_size = strlen($image_data);

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloaded {$image_size} bytes\n", FILE_APPEND);

        // Check size limit (many vision APIs cap image size at about 5MB)
        if ($image_size > 5 * 1024 * 1024) {
            throw new Exception("Image too large: " . round($image_size / (1024*1024), 1) . "MB (max 5MB)");
        }

        // Step 2: Determine media type from URL
        $media_type = 'image/png'; // default
        if (preg_match('/\.(jpg|jpeg)$/i', $image_url)) {
            $media_type = 'image/jpeg';
        } elseif (preg_match('/\.gif$/i', $image_url)) {
            $media_type = 'image/gif';
        } elseif (preg_match('/\.webp$/i', $image_url)) {
            $media_type = 'image/webp';
        }

        // Step 3: Encode to base64
        $image_base64 = base64_encode($image_data);

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Encoded to base64 (" . strlen($image_base64) . " chars)\n", FILE_APPEND);

        // Step 4: Prepare default prompt if not provided
        if (!$prompt) {
            $prompt = "This image is from an SEC filing exhibit. Please analyze it and extract all relevant information, including:
1. What type of chart or graphic is this? (bar chart, line graph, table, infographic, etc.)
2. What data is being presented? Extract all numbers, labels, and text.
3. What are the key takeaways or trends shown?
4. List any specific metrics, percentages, or values visible.

Format your response as structured data that can be easily referenced in financial analysis.";

            if ($context) {
                $prompt .= "\n\nContext: $context";
            }
        }

        // Step 5: Call the vision API (Messages-style request: base64 image block plus a text block)
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Calling vision API...\n", FILE_APPEND);

        $api_key = env_value('VISION_API_KEY', env_value('LLM_API_KEY'));
        if (!$api_key || !env_value('VISION_API_URL')) {
            throw new Exception("Vision analysis needs VISION_API_URL and VISION_API_KEY (or LLM_API_KEY) in .env");
        }

        $api_url = env_value('VISION_API_URL');

        // Build the request payload (Messages-style)
        $payload = [
            'model' => env_value('VISION_MODEL', env_value('LLM_MODEL')),
            'max_tokens' => 2000,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'image',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => $media_type,
                                'data' => $image_base64
                            ]
                        ],
                        [
                            'type' => 'text',
                            'text' => $prompt
                        ]
                    ]
                ]
            ]
        ];

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $api_key
        ];
        if (env_value('VISION_EXTRA_HEADER')) {
            $headers[] = env_value('VISION_EXTRA_HEADER');
        }

        $response = make_request($api_url, 'POST', $headers, json_encode($payload), 'LLM_PROXY');

        if ($response['code'] !== 200) {
            $error_body = $response['body'];
            throw new Exception("Vision API error: HTTP {$response['code']} - $error_body");
        }

        $result = json_decode($response['body'], true);

        if (!isset($result['content'][0]['text'])) {
            throw new Exception("Unexpected API response format: " . json_encode($result));
        }

        $analysis = $result['content'][0]['text'];

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ✓ Analysis complete (" . strlen($analysis) . " chars)\n", FILE_APPEND);

        return [
            'success' => true,
            'analysis' => $analysis,
            'media_type' => $media_type,
            'size_bytes' => $image_size,
            'error' => null
        ];

    } catch (Exception $e) {
        $error_msg = $e->getMessage();
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ERROR: $error_msg\n", FILE_APPEND);

        return [
            'success' => false,
            'analysis' => null,
            'error' => $error_msg
        ];
    }
}

function extract_images_from_exhibit($exhibit_html, $base_url, $options = []) {
    /**
     * Find and extract images from an exhibit HTML
     *
     * @param string $exhibit_html HTML content of exhibit
     * @param string $base_url Base URL for resolving relative image paths
     * @param array $options Configuration options
     * @return array List of image info
     */

    $defaults = [
        'max_images' => 10,
        'min_size_bytes' => 5000, // Skip tiny images (likely icons/logos)
        'skip_patterns' => ['logo', 'icon', 'bullet', 'arrow'] // Skip these in filename/alt
    ];
    $options = array_merge($defaults, $options);

    $dom = new DOMDocument();
    @$dom->loadHTML($exhibit_html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $images = [];
    $img_tags = $xpath->query('//img');

    foreach ($img_tags as $img) {
        $src = $img->getAttribute('src');
        $alt = $img->getAttribute('alt');

        if (empty($src)) {
            continue;
        }

        // Skip if filename suggests it's not a meaningful chart/graphic
        $skip = false;
        foreach ($options['skip_patterns'] as $pattern) {
            if (stripos($src, $pattern) !== false || stripos($alt, $pattern) !== false) {
                $skip = true;
                break;
            }
        }

        if ($skip) {
            continue;
        }

        // Construct full URL
        if (preg_match('/^https?:\/\//', $src)) {
            $full_url = $src;
        } elseif (strpos($src, '/') === 0) {
            $full_url = 'https://www.sec.gov' . $src;
        } else {
            $full_url = $base_url . '/' . $src;
        }

        // Get surrounding context
        $parent = $img->parentNode;
        $context = '';
        if ($parent) {
            $context = trim($parent->textContent);
            $context = substr($context, 0, 200); // Limit context length
        }

        $images[] = [
            'url' => $full_url,
            'alt' => $alt,
            'context' => $context,
            'filename' => basename(parse_url($src, PHP_URL_PATH))
        ];

        if (count($images) >= $options['max_images']) {
            break;
        }
    }

    return $images;
}

function extract_exhibits_with_vision($html_content, $filing_url, $options = []) {
    /**
     * Enhanced exhibit extraction with multimodal vision analysis
     *
     * @param string $html_content Main filing HTML
     * @param string $filing_url URL of main filing
     * @param array $options Configuration
     * @return string Combined exhibit text including vision analysis
     */

    require_once __DIR__ . '/exhibit_extraction.php';

    $debug_log = DATA_DIR . '/debug.log';

    // Default options
    $defaults = [
        'max_exhibits' => 5,
        'max_images_per_exhibit' => 3,
        'enable_vision' => true,
        'prioritize_earnings' => true,
    ];
    $options = array_merge($defaults, $options);

    if (!$options['enable_vision']) {
        // Fall back to standard extraction
        return extract_html_exhibits($html_content, $filing_url, $options);
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting exhibits with vision analysis...\n", FILE_APPEND);

    // Find exhibits (reuse existing function)
    $exhibits = find_html_exhibits($html_content, $filing_url);

    if (empty($exhibits)) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   No HTML exhibits found\n", FILE_APPEND);
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Found " . count($exhibits) . " HTML exhibits\n", FILE_APPEND);

    // Prioritize exhibits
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

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Processing " . count($exhibits) . " exhibits with vision\n", FILE_APPEND);

    $exhibit_texts = [];
    $count = 0;

    foreach ($exhibits as $exhibit) {
        $count++;
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   [$count/" . count($exhibits) . "] Processing: {$exhibit['href']}\n", FILE_APPEND);

        try {
            // Download exhibit
            $response = make_request($exhibit['url']);

            if ($response['code'] !== 200) {
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   WARNING: HTTP {$response['code']}\n", FILE_APPEND);
                continue;
            }

            $exhibit_html = $response['body'];

            // Extract text (standard)
            $dom = new DOMDocument();
            @$dom->loadHTML($exhibit_html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($dom);

            foreach ($xpath->query('//script | //style') as $node) {
                $node->parentNode->removeChild($node);
            }

            $text = $dom->textContent;
            $lines = explode("\n", $text);
            $cleaned_lines = [];
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line) && strlen($line) > 2) {
                    $cleaned_lines[] = $line;
                }
            }
            $cleaned_text = implode("\n", $cleaned_lines);

            // Find images in exhibit
            $base_url = dirname($exhibit['url']);
            $images = extract_images_from_exhibit($exhibit_html, $base_url, [
                'max_images' => $options['max_images_per_exhibit']
            ]);

            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Found " . count($images) . " images in exhibit\n", FILE_APPEND);

            // Analyze images with vision IN PARALLEL for speed
            $vision_analyses = [];
            if (!empty($images)) {
                require_once __DIR__ . '/image_analysis_parallel.php';

                // Prepare context array
                $context_array = array_map(function($img) { return $img['context']; }, $images);

                // Analyze all images in parallel
                $parallel_results = analyze_images_parallel($images, $context_array);

                // Convert results to format expected by exhibit formatting
                foreach ($parallel_results as $result) {
                    if ($result['success']) {
                        $vision_analyses[] = [
                            'filename' => $result['filename'],
                            'alt' => $result['alt'],
                            'context' => $result['context'],
                            'analysis' => $result['analysis']
                        ];
                    }
                }
            }

            // Format exhibit section
            $exhibit_section = [];
            $exhibit_section[] = "\n" . str_repeat("=", 80);
            $exhibit_section[] = "HTML EXHIBIT: {$exhibit['text']}";
            $exhibit_section[] = "Type: {$exhibit['type']}";
            $exhibit_section[] = "File: {$exhibit['href']}";
            $exhibit_section[] = str_repeat("-", 80);
            $exhibit_section[] = $cleaned_text;

            // Add vision analyses
            if (!empty($vision_analyses)) {
                $exhibit_section[] = "\n[CHART/GRAPHIC ANALYSIS]";
                foreach ($vision_analyses as $va) {
                    $exhibit_section[] = "\nImage: {$va['filename']}";
                    if ($va['alt']) {
                        $exhibit_section[] = "Alt text: {$va['alt']}";
                    }
                    if ($va['context']) {
                        $exhibit_section[] = "Context: {$va['context']}";
                    }
                    $exhibit_section[] = "\nAI Analysis:";
                    $exhibit_section[] = $va['analysis'];
                    $exhibit_section[] = str_repeat("-", 40);
                }
            }

            $exhibit_section[] = str_repeat("=", 80);

            $exhibit_texts[] = implode("\n", $exhibit_section);

            // No delay between exhibits - already have delays between images

        } catch (Exception $e) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ERROR: {$e->getMessage()}\n", FILE_APPEND);
        }
    }

    if (empty($exhibit_texts)) {
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ✓ Successfully extracted " . count($exhibit_texts) . " exhibits with vision\n", FILE_APPEND);

    $header = "\nHTML EXHIBITS (WITH VISION ANALYSIS):\n" . str_repeat("=", 80) . "\n";
    return $header . implode("\n\n", $exhibit_texts);
}

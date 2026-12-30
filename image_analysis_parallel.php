<?php
/**
 * Parallel Image Analysis - Process multiple images simultaneously
 */

function analyze_images_parallel($images, $context_array = []) {
    /**
     * Analyze multiple images in parallel using curl_multi
     *
     * @param array $images Array of image info [['url' => ..., 'filename' => ..., ...], ...]
     * @param array $context_array Array of context strings for each image
     * @return array Results for each image
     */

    $debug_log = DATA_DIR . '/debug.log';

    if (empty($images)) {
        return [];
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Starting parallel analysis of " . count($images) . " images\n", FILE_APPEND);

    $api_key = env_value('VISION_API_KEY', env_value('LLM_API_KEY'));
    if (!$api_key || !env_value('VISION_API_URL')) {
        throw new Exception("Vision analysis needs VISION_API_URL and VISION_API_KEY (or LLM_API_KEY) in .env");
    }

    $api_url = env_value('VISION_API_URL');

    // Step 1: Download all images in parallel
    $mh = curl_multi_init();
    $download_handles = [];
    $image_data = [];

    foreach ($images as $idx => $image) {
        if (!is_sec_url($image['url'])) {
            continue;   // images are only fetched from sec.gov
        }
        $ch = curl_init();

        // Match make_request() settings exactly
        curl_setopt($ch, CURLOPT_URL, $image['url']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        // Set headers (SEC requires proper User-Agent)
        $headers = [
            'User-Agent: ' . USER_AGENT,
            'Accept: */*'
        ];
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        if (env_value('SEC_PROXY')) {
            curl_setopt($ch, CURLOPT_PROXY, env_value('SEC_PROXY'));
        }

        curl_multi_add_handle($mh, $ch);
        $download_handles[$idx] = $ch;
    }

    // Execute all downloads in parallel
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running > 0);

    // Collect downloaded image data
    $download_success = 0;
    foreach ($download_handles as $idx => $ch) {
        $response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);

        if ($response_code === 200) {
            $content = curl_multi_getcontent($ch);
            if ($content && strlen($content) > 0) {
                $image_data[$idx] = $content;
                $download_success++;
            } else {
                $image_data[$idx] = null;
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]     Download failed for {$images[$idx]['filename']}: empty content\n", FILE_APPEND);
            }
        } else {
            $image_data[$idx] = null;
            $error_msg = $curl_error ? $curl_error : "HTTP $response_code";
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]     Download failed for {$images[$idx]['filename']}: $error_msg\n", FILE_APPEND);
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloaded $download_success/" . count($images) . " images successfully\n", FILE_APPEND);

    // Step 2: Prepare vision API requests for all images
    $vision_handles = [];
    $mh = curl_multi_init();

    foreach ($images as $idx => $image) {
        if (!isset($image_data[$idx]) || $image_data[$idx] === null) {
            continue; // Skip failed downloads
        }

        $img_bytes = $image_data[$idx];
        $img_size = strlen($img_bytes);

        // Check size limit
        if ($img_size > 5 * 1024 * 1024) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]     Skipping {$image['filename']}: too large (" . round($img_size/(1024*1024), 1) . " MB)\n", FILE_APPEND);
            continue;
        }

        // Determine media type
        $media_type = 'image/png';
        if (preg_match('/\.(jpg|jpeg)$/i', $image['url'])) {
            $media_type = 'image/jpeg';
        } elseif (preg_match('/\.gif$/i', $image['url'])) {
            $media_type = 'image/gif';
        }

        // Encode to base64
        $image_base64 = base64_encode($img_bytes);

        // Build prompt
        $context = isset($context_array[$idx]) ? $context_array[$idx] : ($image['context'] ?? '');
        $prompt = "This image is from an SEC filing exhibit. Please analyze it and extract all relevant information, including:
1. What type of chart or graphic is this? (bar chart, line graph, table, infographic, etc.)
2. What data is being presented? Extract all numbers, labels, and text.
3. What are the key takeaways or trends shown?
4. List any specific metrics, percentages, or values visible.

Format your response as structured data that can be easily referenced in financial analysis.";

        if ($context) {
            $prompt .= "\n\nContext: $context";
        }

        // Build request payload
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

        // Create cURL handle for vision API
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        if (env_value('LLM_PROXY')) {
            curl_setopt($ch, CURLOPT_PROXY, env_value('LLM_PROXY'));
        }

        curl_multi_add_handle($mh, $ch);
        $vision_handles[$idx] = [
            'handle' => $ch,
            'image' => $image,
            'media_type' => $media_type,
            'size_bytes' => $img_size
        ];
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Sending " . count($vision_handles) . " vision API requests in parallel\n", FILE_APPEND);

    // Step 3: Execute all vision API calls in parallel
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running > 0);

    // Step 4: Collect results
    $results = [];
    foreach ($vision_handles as $idx => $handle_info) {
        $ch = $handle_info['handle'];
        $image = $handle_info['image'];

        $response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $response_body = curl_multi_getcontent($ch);

        if ($response_code === 200 && $response_body) {
            $result = json_decode($response_body, true);
            if (isset($result['content'][0]['text'])) {
                $results[$idx] = [
                    'success' => true,
                    'analysis' => $result['content'][0]['text'],
                    'media_type' => $handle_info['media_type'],
                    'size_bytes' => $handle_info['size_bytes'],
                    'filename' => $image['filename'],
                    'alt' => $image['alt'] ?? '',
                    'context' => $image['context'] ?? '',
                    'error' => null
                ];
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]     ✓ {$image['filename']}: " . strlen($result['content'][0]['text']) . " chars\n", FILE_APPEND);
            } else {
                $results[$idx] = [
                    'success' => false,
                    'error' => "Unexpected API response format",
                    'filename' => $image['filename']
                ];
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]     ✗ {$image['filename']}: unexpected format\n", FILE_APPEND);
            }
        } else {
            $results[$idx] = [
                'success' => false,
                'error' => "Vision API error: HTTP $response_code",
                'filename' => $image['filename']
            ];
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]     ✗ {$image['filename']}: HTTP $response_code\n", FILE_APPEND);
        }

        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }

    curl_multi_close($mh);

    $success_count = count(array_filter($results, function($r) { return $r['success']; }));
    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ✓ Parallel analysis complete: $success_count/" . count($results) . " successful\n", FILE_APPEND);

    return $results;
}

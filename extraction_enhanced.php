<?php
/**
 * Enhanced SEC Filing Extraction
 * Port of Python sec_analyzer3.py enhanced extraction features
 *
 * Features:
 * - XBRL/iXBRL data extraction
 * - Filing metadata (DEI) extraction
 * - Financial statement identification
 * - Structured table extraction
 * - Enhanced text cleaning
 */

// ============================================================================
// METADATA EXTRACTION
// ============================================================================

function extract_filing_metadata($html_content) {
    /**
     * Extract DEI (Document and Entity Information) metadata from filing
     *
     * @param string $html_content HTML content of the filing
     * @return array Associative array of metadata fields
     */
    $metadata = [];

    // Load HTML into DOMDocument
    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Common DEI fields (these appear in inline XBRL)
    $dei_fields = [
        'EntityRegistrantName' => 'Company Name',
        'EntityCentralIndexKey' => 'CIK',
        'DocumentType' => 'Document Type',
        'DocumentPeriodEndDate' => 'Period End Date',
        'CurrentFiscalYearEndDate' => 'Fiscal Year End',
        'EntityCommonStockSharesOutstanding' => 'Shares Outstanding',
        'DocumentFiscalYearFocus' => 'Fiscal Year',
        'DocumentFiscalPeriodFocus' => 'Fiscal Period',
        'EntityFilerCategory' => 'Filer Category',
        'TradingSymbol' => 'Trading Symbol'
    ];

    foreach ($dei_fields as $field => $label) {
        // Try multiple tag patterns
        foreach (['dei:' . $field, $field] as $pattern) {
            // Find elements with name attribute containing the pattern (case-insensitive)
            $query = "//*[contains(translate(@name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '"
                   . strtolower($pattern) . "')]";
            $nodes = $xpath->query($query);

            if ($nodes->length > 0) {
                $value = trim($nodes->item(0)->textContent);
                if (!empty($value)) {
                    $metadata[$label] = $value;
                    break;
                }
            }
        }
    }

    return $metadata;
}

// ============================================================================
// XBRL EXTRACTION
// ============================================================================

function extract_xbrl_facts($html_content) {
    /**
     * Extract structured XBRL/iXBRL data from filing
     *
     * @param string $html_content HTML content of the filing
     * @return array Associative array of XBRL facts
     */
    $facts = [];

    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // XBRL namespace patterns to look for
    $xbrl_patterns = ['us-gaap:', 'dei:', 'ifrs-full:'];

    foreach ($xbrl_patterns as $pattern) {
        // Find all elements with name attribute containing the pattern
        $query = "//*[contains(@name, '" . $pattern . "')]";
        $nodes = $xpath->query($query);

        foreach ($nodes as $node) {
            $concept = $node->getAttribute('name');
            $value = trim($node->textContent);
            $context = $node->getAttribute('contextref');
            $unit = $node->getAttribute('unitref');
            $decimals = $node->getAttribute('decimals');

            // Skip if value is empty or too long (likely not a fact)
            if (empty($value) || strlen($value) > 100) {
                continue;
            }

            // Try to extract period from context
            $period = null;
            if (!empty($context)) {
                $context_query = "//*[@id='" . $context . "']";
                $context_nodes = $xpath->query($context_query);

                if ($context_nodes->length > 0) {
                    $context_text = $context_nodes->item(0)->textContent;
                    // Look for date pattern YYYY-MM-DD
                    if (preg_match('/(\d{4}-\d{2}-\d{2})/', $context_text, $matches)) {
                        $period = $matches[1];
                    }
                }
            }

            // Store the fact
            $clean_concept = (strpos($concept, ':') !== false)
                ? explode(':', $concept)[1]
                : $concept;

            if (!isset($facts[$clean_concept])) {
                $facts[$clean_concept] = [];
            }

            $facts[$clean_concept][] = [
                'value' => $value,
                'period' => $period,
                'unit' => $unit,
                'decimals' => $decimals,
                'context' => $context
            ];
        }
    }

    return $facts;
}

function format_xbrl_facts($facts) {
    /**
     * Format XBRL facts into readable text
     *
     * @param array $facts Array of XBRL facts
     * @return string Formatted text output
     */
    if (empty($facts)) {
        return "";
    }

    $lines = [];
    $lines[] = "STRUCTURED FINANCIAL DATA (XBRL):";
    $lines[] = str_repeat("=", 80);

    // Key concepts to prioritize
    $priority_concepts = [
        'Assets', 'AssetsCurrent', 'Liabilities', 'LiabilitiesCurrent',
        'StockholdersEquity', 'Revenues', 'RevenueFromContractWithCustomerExcludingAssessedTax',
        'NetIncomeLoss', 'OperatingIncomeLoss', 'GrossProfit',
        'EarningsPerShareBasic', 'EarningsPerShareDiluted',
        'CashAndCashEquivalentsAtCarryingValue', 'PropertyPlantAndEquipmentNet'
    ];

    // First, output priority concepts
    foreach ($priority_concepts as $concept) {
        if (isset($facts[$concept])) {
            foreach ($facts[$concept] as $fact) {
                $period_str = !empty($fact['period']) ? " ({$fact['period']})" : "";
                $unit_str = !empty($fact['unit']) ? " {$fact['unit']}" : "";
                $lines[] = "{$concept}: {$fact['value']}{$unit_str}{$period_str}";
            }
        }
    }

    // Then output other significant concepts (limit to avoid clutter)
    $other_count = 0;
    foreach ($facts as $concept => $fact_list) {
        if (!in_array($concept, $priority_concepts) && $other_count < 20) {
            $fact = $fact_list[0]; // Only first instance
            $period_str = !empty($fact['period']) ? " ({$fact['period']})" : "";
            $lines[] = "{$concept}: {$fact['value']}{$period_str}";
            $other_count++;
        }
    }

    $lines[] = str_repeat("=", 80);
    return implode("\n", $lines);
}

// ============================================================================
// FINANCIAL STATEMENT EXTRACTION
// ============================================================================

function extract_financial_statements($html_content) {
    /**
     * Identify and extract key financial statements
     *
     * @param string $html_content HTML content of the filing
     * @return array Associative array of financial statements
     */
    $statements = [];

    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Common financial statement patterns
    $statement_patterns = [
        'Balance Sheet' => [
            'consolidated balance sheet', 'balance sheet', 'statement of financial position',
            'statement of financial condition', 'consolidated statements of financial position'
        ],
        'Income Statement' => [
            'consolidated statement of income', 'income statement', 'statement of operations',
            'statement of earnings', 'consolidated statements of operations',
            'consolidated statements of income'
        ],
        'Cash Flow Statement' => [
            'consolidated statement of cash flow', 'cash flow', 'statement of cash flows',
            'consolidated statements of cash flows'
        ],
        'Stockholders Equity' => [
            'stockholders equity', "shareholders' equity", 'statement of equity',
            'consolidated statements of stockholders equity',
            'consolidated statements of shareholders equity'
        ]
    ];

    foreach ($statement_patterns as $stmt_name => $patterns) {
        foreach ($patterns as $pattern) {
            // Escape single quotes in pattern for XPath
            $safe_pattern = str_replace("'", "&apos;", strtolower($pattern));

            // Find text elements that might be headers
            $query = "//p[contains(translate(., 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '"
                   . $safe_pattern . "')] | "
                   . "//div[contains(translate(., 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '"
                   . $safe_pattern . "')] | "
                   . "//b[contains(translate(., 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '"
                   . $safe_pattern . "')] | "
                   . "//strong[contains(translate(., 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), '"
                   . $safe_pattern . "')]";

            $nodes = @$xpath->query($query);

            if ($nodes === false) {
                // XPath query failed, skip this pattern
                continue;
            }

            foreach ($nodes as $node) {
                // Look for the next table after this header
                $table_query = "following::table[1]";
                $table_nodes = $xpath->query($table_query, $node);

                if ($table_nodes->length > 0) {
                    $table = $table_nodes->item(0);
                    $table_html = $dom->saveHTML($table);
                    $table_text = extract_table_to_text($table_html);

                    if (!empty($table_text)) {
                        $statements[$stmt_name] = $table_text;
                        break 2; // Found this statement, move to next
                    }
                }
            }
        }
    }

    return $statements;
}

function format_financial_statements($statements) {
    /**
     * Format extracted financial statements into text
     *
     * @param array $statements Array of financial statements
     * @return string Formatted text output
     */
    if (empty($statements)) {
        return "";
    }

    $lines = [];
    $lines[] = "FINANCIAL STATEMENTS:";
    $lines[] = str_repeat("=", 80);

    foreach ($statements as $stmt_name => $stmt_content) {
        $lines[] = "";
        $lines[] = strtoupper($stmt_name) . ":";
        $lines[] = str_repeat("-", 80);
        $lines[] = $stmt_content;
        $lines[] = "";
    }

    $lines[] = str_repeat("=", 80);
    return implode("\n", $lines);
}

// ============================================================================
// TABLE EXTRACTION
// ============================================================================

function extract_tables_structured($html_content) {
    /**
     * Extract tables with full structure preservation
     * PHP equivalent of pandas table extraction
     *
     * @param string $html_content HTML content of the filing
     * @return string Formatted tables as text
     */
    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $tables = $xpath->query('//table');
    $table_texts = [];

    $table_num = 0;
    foreach ($tables as $table) {
        $table_num++;

        // Extract table data
        $rows = $xpath->query('.//tr', $table);

        // Skip very small tables (likely navigation/formatting)
        if ($rows->length < 2) {
            continue;
        }

        $table_data = [];
        $max_cols = 0;

        foreach ($rows as $row) {
            $cells = $xpath->query('.//td | .//th', $row);
            $row_data = [];

            foreach ($cells as $cell) {
                $colspan = $cell->hasAttribute('colspan') ? (int)$cell->getAttribute('colspan') : 1;
                $text = trim($cell->textContent);

                // Add cell value
                $row_data[] = $text;

                // Handle colspan by adding empty cells
                for ($i = 1; $i < $colspan; $i++) {
                    $row_data[] = '';
                }
            }

            if (!empty($row_data)) {
                $table_data[] = $row_data;
                $max_cols = max($max_cols, count($row_data));
            }
        }

        // Skip empty or single-column tables
        if (empty($table_data) || $max_cols < 2) {
            continue;
        }

        // Skip very large tables (likely data dumps)
        if (count($table_data) > 100 || $max_cols > 20) {
            continue;
        }

        // Normalize all rows to same column count
        foreach ($table_data as &$row) {
            while (count($row) < $max_cols) {
                $row[] = '';
            }
        }

        // Convert to markdown-style table
        $table_text = convert_table_to_markdown($table_data);

        if (!empty($table_text)) {
            $table_texts[] = "\n[TABLE {$table_num} - " . count($table_data) . " rows x {$max_cols} cols]\n{$table_text}\n";
        }
    }

    return implode("\n", $table_texts);
}

function extract_table_to_text($table_html) {
    /**
     * Extract a single table to text format
     *
     * @param string $table_html HTML of a single table
     * @return string Text representation of the table
     */
    $dom = new DOMDocument();
    @$dom->loadHTML($table_html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $rows = $xpath->query('//tr');
    $lines = [];

    foreach ($rows as $row) {
        $cells = $xpath->query('.//td | .//th', $row);
        $cell_values = [];

        foreach ($cells as $cell) {
            $cell_values[] = trim($cell->textContent);
        }

        if (!empty($cell_values)) {
            $lines[] = implode(' | ', $cell_values);
        }
    }

    return implode("\n", $lines);
}

function convert_table_to_markdown($table_data) {
    /**
     * Convert table data array to markdown format
     *
     * @param array $table_data 2D array of table cells
     * @return string Markdown formatted table
     */
    if (empty($table_data)) {
        return "";
    }

    $lines = [];

    // Determine column widths
    $num_cols = count($table_data[0]);
    $col_widths = array_fill(0, $num_cols, 0);

    foreach ($table_data as $row) {
        foreach ($row as $col_idx => $cell) {
            $col_widths[$col_idx] = max($col_widths[$col_idx], mb_strlen($cell));
        }
    }

    // Limit column widths to reasonable max
    foreach ($col_widths as &$width) {
        $width = min($width, 40);
    }

    // First row (header)
    if (count($table_data) > 0) {
        $header_parts = [];
        foreach ($table_data[0] as $col_idx => $cell) {
            $cell = mb_substr($cell, 0, 40); // Truncate long cells
            $header_parts[] = str_pad($cell, $col_widths[$col_idx]);
        }
        $lines[] = '| ' . implode(' | ', $header_parts) . ' |';

        // Separator row
        $sep_parts = [];
        foreach ($col_widths as $width) {
            $sep_parts[] = str_repeat('-', $width);
        }
        $lines[] = '| ' . implode(' | ', $sep_parts) . ' |';
    }

    // Data rows
    for ($i = 1; $i < count($table_data); $i++) {
        $row_parts = [];
        foreach ($table_data[$i] as $col_idx => $cell) {
            $cell = mb_substr($cell, 0, 40); // Truncate long cells
            $row_parts[] = str_pad($cell, $col_widths[$col_idx]);
        }
        $lines[] = '| ' . implode(' | ', $row_parts) . ' |';

        // Limit number of rows to prevent huge output
        if ($i > 50) {
            $lines[] = '| ... (table truncated) ... |';
            break;
        }
    }

    return implode("\n", $lines);
}

// ============================================================================
// MAIN ENHANCED EXTRACTION
// ============================================================================

function extract_text_from_html_enhanced($html_content, $quick_mode = false, $filing_url = null, $form_type = null, $index_html = null) {
    /**
     * Enhanced text extraction with XBRL, structured tables, metadata, and PDFs
     * Main extraction function that combines all enhancements
     *
     * @param string $html_content The HTML content to extract from (main document)
     * @param bool $quick_mode If true, skip slow XBRL/table extraction
     * @param string $filing_url URL of the filing (for PDF extraction)
     * @param string $form_type Form type (for PDF extraction decisions)
     * @param string $index_html Index page HTML (for finding exhibits) - optional
     * @return string Fully formatted extracted text
     */
    $debug_log = DATA_DIR . '/debug.log';
    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Starting enhanced extraction (quick_mode: " . ($quick_mode ? 'true' : 'false') . ")\n", FILE_APPEND);

    $components = [];

    if ($quick_mode) {
        // Fast mode - skip slow extractions
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Fast mode: skipping XBRL/tables/statements\n", FILE_APPEND);
        $metadata = [];
        $xbrl_facts = [];
        $financial_statements = [];
        $tables_text = "";
    } else {
        // Full mode - extract everything
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting filing metadata...\n", FILE_APPEND);
        $metadata = extract_filing_metadata($html_content);

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting XBRL facts...\n", FILE_APPEND);
        $xbrl_facts = extract_xbrl_facts($html_content);

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Identifying financial statements...\n", FILE_APPEND);
        $financial_statements = extract_financial_statements($html_content);

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting structured tables...\n", FILE_APPEND);
        $tables_text = extract_tables_structured($html_content);
    }

    // Remove script and style elements, get main text
    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting body text...\n", FILE_APPEND);
    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Remove script and style tags
    foreach ($xpath->query('//script | //style') as $node) {
        $node->parentNode->removeChild($node);
    }

    // Get cleaned text
    $text = $dom->textContent;

    // Clean up text - remove extra whitespace
    $lines = explode("\n", $text);
    $cleaned_lines = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (!empty($line)) {
            $cleaned_lines[] = $line;
        }
    }
    $cleaned_text = implode("\n", $cleaned_lines);

    // Combine all components with clear section markers

    // Add metadata section
    if (!empty($metadata)) {
        $meta_lines = ["FILING METADATA:", str_repeat("=", 80)];
        foreach ($metadata as $key => $value) {
            $meta_lines[] = "{$key}: {$value}";
        }
        $meta_lines[] = str_repeat("=", 80);
        $components[] = implode("\n", $meta_lines);
    }

    // Add XBRL facts
    $xbrl_text = format_xbrl_facts($xbrl_facts);
    if (!empty($xbrl_text)) {
        $components[] = $xbrl_text;
    }

    // Add financial statements
    $statements_text = format_financial_statements($financial_statements);
    if (!empty($statements_text)) {
        $components[] = $statements_text;
    }

    // Add structured tables
    if (!empty($tables_text)) {
        $components[] = "\nADDITIONAL TABLES:\n{$tables_text}";
    }

    // Add HTML exhibits (if enabled and URL provided) - BEFORE PDFs
    if (!$quick_mode && $filing_url) {
        // Use index HTML for finding exhibits if available, otherwise use main document HTML
        $html_for_exhibits = $index_html ? $index_html : $html_content;

        // Check if vision analysis is enabled
        if (FEATURES['enable_vision_analysis'] && vision_configured()) {
            require_once __DIR__ . '/image_analysis_multimodal.php';

            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting HTML exhibits with vision analysis...\n", FILE_APPEND);

            $html_options = [
                'max_exhibits' => 10,  // All exhibits
                'max_images_per_exhibit' => 10,  // All images (reasonable limit)
                'enable_vision' => true,
                'prioritize_earnings' => true
            ];
            $html_exhibits = extract_exhibits_with_vision($html_for_exhibits, $filing_url, $html_options);
        } else {
            require_once __DIR__ . '/exhibit_extraction.php';

            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting HTML exhibits (text only)...\n", FILE_APPEND);

            $html_options = ['max_exhibits' => 10, 'prioritize_earnings' => true];
            $html_exhibits = extract_html_exhibits($html_for_exhibits, $filing_url, $html_options);
        }

        if (!empty($html_exhibits)) {
            $components[] = $html_exhibits;
        }
    }

    // Add PDF exhibits (if enabled and URL provided)
    if (!$quick_mode && $filing_url && FEATURES['enable_pdf_extraction']) {
        require_once __DIR__ . '/pdf_extraction.php';

        if (pdf_extraction_available() && should_extract_pdfs($form_type)) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracting PDF exhibits...\n", FILE_APPEND);

            $pdf_options = get_pdf_extraction_options($form_type);
            $pdf_text = extract_pdf_exhibits($html_content, $filing_url, $pdf_options);

            if (!empty($pdf_text)) {
                $components[] = $pdf_text;
            }
        } else {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   PDF extraction skipped (not available or not applicable)\n", FILE_APPEND);
        }
    }

    // Add main text content
    $components[] = "\nFULL DOCUMENT TEXT:\n" . str_repeat("=", 80) . "\n{$cleaned_text}";

    // Combine everything
    $full_text = implode("\n\n", $components);

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ✅ Extracted " . number_format(strlen($full_text)) . " characters\n", FILE_APPEND);

    return $full_text;
}

// ============================================================================
// BACKWARD COMPATIBILITY
// ============================================================================

function extract_text_from_html($html_content, $filing_url = null, $form_type = null) {
    /**
     * Backward compatibility wrapper
     * Defaults to full extraction with PDFs if URL provided
     *
     * @param string $html_content HTML content to extract from
     * @param string $filing_url URL of the filing (optional, for PDF extraction)
     * @param string $form_type Form type (optional, for PDF extraction)
     * @return string Extracted text
     */
    return extract_text_from_html_enhanced($html_content, false, $filing_url, $form_type);
}

<?php
// Set default timezone for all client operations to Melbourne time (AEST/AEDT)
date_default_timezone_set('Australia/Melbourne');

/**
 * AI API Client - Drop-in Class for Client Applications
 * 
 * This is a self-contained client class that can be copied into any PHP project
 * to interact with the AI API middleware. It handles authentication, request
 * formatting, error handling, and response parsing.
 * 
 * IMPORTANT: This script should not have model specific code.  All model specific code should be in the middleware providers
 * 
 * @author AI API Middleware
 * @version 1.0.0
 */

/**
 * Exception thrown when rate limiting is encountered
 */
class AIApiRateLimitException extends Exception
{
    private int $retryAfter;
    private array $rateLimitInfo;

    public function __construct(string $message, int $retryAfter = 0, array $rateLimitInfo = [])
    {
        parent::__construct($message);
        $this->retryAfter = $retryAfter;
        $this->rateLimitInfo = $rateLimitInfo;
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    public function getRateLimitInfo(): array
    {
        return $this->rateLimitInfo;
    }
}

class AIApiClient
{
    /**
     * @var string Middleware base URL
     */
    private string $middlewareUrl;

    /**
     * @var string API key for middleware authentication
     */
    private string $apiKey;

    /**
     * @var int Request timeout in seconds
     */
    private int $timeout;

    /**
     * @var array Default request options
     */
    private array $defaultOptions;
    
    /**
     * @var bool Debug mode for more detailed error messages
     */
    private bool $debug = false;

    // Response caching properties
    private ?array $lastResponse = null;
    private ?array $lastRawResponse = null;
    private ?float $lastRequestTime = null;
    
    // Deprecated properties - use getLastTokens() and getLastCost() methods instead
    /**
     * @deprecated Use getLastTokens() method instead
     */
    private ?array $lastTokens = null;
    
    /**
     * @deprecated Use getLastCost() method instead  
     */
    private ?array $lastCost = null;

    // Logging properties
    private static string $logFile;
    private static int $maxLogSize = 10485760; // 10MB
    private static int $maxLogFiles = 5;
    private const LOG_SEPARATOR = "\n--------------------------------------------------------------------------------\n";
    private static $debugCallback = null;

    /**
     * Initialize logging
     * 
     * @param string|null $logFile Optional custom log file path
     * @param callable|null $debugCallback Optional callback to check if debug mode is enabled
     * @return void
     */
    public static function initLogging(?string $logFile = null, ?callable $debugCallback = null): void
    {
        if ($logFile === null) {
            // Default to logs directory in project root (two levels up from client script)
            $logFile = dirname(__FILE__) . '/../logs/aiapi2-debug.log';
        }
        
        // Ensure logs directory exists
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        
        self::$logFile = $logFile;
        self::$debugCallback = $debugCallback;
        
        // Rotate logs if needed
        self::rotateLogs();
        
        // Add initial log entry
        self::log("Logger initialized", 'info', [
            'log_file' => $logFile,
            'max_size' => self::$maxLogSize,
            'max_files' => self::$maxLogFiles
        ]);
    }

    /**
     * Check if debug mode is enabled
     * 
     * @return bool
     */
    private static function isDebugEnabled(): bool
    {
        if (self::$debugCallback && is_callable(self::$debugCallback)) {
            return call_user_func(self::$debugCallback);
        }
        
        // Default to always enabled if no callback is set
        return true;
    }

    /**
     * Log a message with optional context
     * 
     * @param string $message The message to log
     * @param string $level Log level (debug, info, warning, error)
     * @param array $context Additional context data
     * @return void
     */
    private static function log(string $message, string $level, array $context = []): void
    {
        // Only log if debug is enabled or if it's an error
        if ($level !== 'error' && !self::isDebugEnabled()) {
            return;
        }
        
        if (!isset(self::$logFile)) {
            self::initLogging();
        }
        
        $timestamp = date('Y-m-d H:i:s');
        $logEntry = [
            'timestamp' => $timestamp,
            'level' => strtoupper($level),
            'message' => $message
        ];
        
        if (!empty($context)) {
            $logEntry['context'] = $context;
        }
        
        // Add memory usage
        $logEntry['memory'] = [
            'current' => self::formatBytes(memory_get_usage()),
            'peak' => self::formatBytes(memory_get_peak_usage())
        ];
        
        // Pretty print the log entry with 4-space indentation
        $logLine = self::LOG_SEPARATOR . 
                  json_encode($logEntry, 
                      JSON_PRETTY_PRINT | 
                      JSON_UNESCAPED_SLASHES | 
                      JSON_UNESCAPED_UNICODE | 
                      JSON_UNESCAPED_LINE_TERMINATORS
                  ) . "\n";
        
        // Write to log file
        file_put_contents(self::$logFile, $logLine, FILE_APPEND | LOCK_EX);
    }

    /**
     * Log a debug message
     * 
     * @param string $message The message to log
     * @param array $context Additional context data
     * @return void
     */
    public static function debug(string $message, array $context = []): void
    {
        self::log($message, 'debug', $context);
    }

    /**
     * Log an info message
     * 
     * @param string $message The message to log
     * @param array $context Additional context data
     * @return void
     */
    public static function info(string $message, array $context = []): void
    {
        self::log($message, 'info', $context);
    }

    /**
     * Log a warning message
     * 
     * @param string $message The message to log
     * @param array $context Additional context data
     * @return void
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log($message, 'warning', $context);
    }

    /**
     * Log an error message
     * 
     * @param string $message The message to log
     * @param array $context Additional context data
     * @return void
     */
    public static function error(string $message, array $context = []): void
    {
        self::log($message, 'error', $context);
    }

    /**
     * Log an exception and then throw it
     * 
     * This method ensures all thrown exceptions are logged to the debug logger
     * before being thrown, providing comprehensive error tracking.
     * 
     * @param string $message The exception message
     * @param array $context Additional context data for logging
     * @param string $exceptionClass The exception class to throw (default: Exception)
     * @param int $code The exception code (default: 0)
     * @param Throwable|null $previous Previous exception for chaining
     * @throws Exception|AIApiRateLimitException The specified exception
     * @return never This method never returns as it always throws
     */
    private function logAndThrow(
        string $message, 
        array $context = [], 
        string $exceptionClass = 'Exception',
        int $code = 0,
        ?Throwable $previous = null
    ): never {
        // Add exception details to context
        $logContext = array_merge($context, [
            'exception_class' => $exceptionClass,
            'exception_code' => $code,
            'stack_trace' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5)
        ]);

        // Log the exception before throwing
        self::error("Exception being thrown: $message", $logContext);

        // Throw the appropriate exception type
        if ($exceptionClass === 'AIApiRateLimitException') {
            $retryAfter = $context['retry_after'] ?? 0;
            $rateLimitInfo = $context['rate_limit_info'] ?? [];
            throw new AIApiRateLimitException($message, $retryAfter, $rateLimitInfo);
        } else {
            throw new $exceptionClass($message, $code, $previous);
        }
    }

    /**
     * Format bytes to human readable format
     * 
     * @param int $bytes Number of bytes
     * @param int $precision Number of decimal places
     * @return string Formatted string
     */
    private static function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    /**
     * Rotate log files if current log exceeds max size
     * 
     * @return void
     */
    private static function rotateLogs(): void
    {
        if (!file_exists(self::$logFile)) {
            return;
        }
        
        if (filesize(self::$logFile) < self::$maxLogSize) {
            return;
        }
        
        // Rotate existing log files
        for ($i = self::$maxLogFiles - 1; $i >= 1; $i--) {
            $oldFile = self::$logFile . '.' . $i;
            $newFile = self::$logFile . '.' . ($i + 1);
            
            if (file_exists($oldFile)) {
                if ($i === self::$maxLogFiles - 1) {
                    unlink($oldFile);
                } else {
                    rename($oldFile, $newFile);
                }
            }
        }
        
        // Move current log file
        rename(self::$logFile, self::$logFile . '.1');
        
        // Add log rotation entry to new file
        self::info("Log file rotated", [
            'old_file' => self::$logFile . '.1',
            'new_file' => self::$logFile,
            'size' => self::formatBytes(filesize(self::$logFile . '.1'))
        ]);
    }

    /**
     * Constructor
     * 
     * @param array $config Configuration array with middleware_url and api_key
     * @throws Exception If configuration is invalid
     */
    public function __construct(array $config)
    {
        // Initialize logging if not already done
        if (!isset(self::$logFile)) {
            self::initLogging();
        }

        // Set default middleware URL if not provided
        if (empty($config['middleware_url'])) {
            $config['middleware_url'] = 'https://api2.dygiphy.com.au';
        }

        if (empty($config['api_key'])) {
            $this->logAndThrow('api_key is required in configuration', [
                'method' => '__construct',
                'provided_config_keys' => array_keys($config)
            ]);
        }

        // Set configuration properties
        $this->middlewareUrl = rtrim($config['middleware_url'], '/');
        $this->apiKey = $config['api_key'];
        $this->timeout = $config['timeout'] ?? 60;
        $this->debug = $config['debug'] ?? false;

        // Set default request options
        $this->defaultOptions = [
            'temperature' => 0.7
        ];

        // Log client initialization
        self::info("Client initialized", [
            'middleware_url' => $this->middlewareUrl,
            'timeout' => $this->timeout,
            'debug_mode' => $this->debug
        ]);
    }

    /**
     * Send a prompt to the AI middleware
     * 
     * @param array $params Request parameters
     * @return array Standardised response
     * @throws Exception If request fails
     */
    public function prompt(array $params): array
    {
        // Validate required parameters
        if (empty($params['model'])) {
            $this->logAndThrow('model parameter is required', [
                'method' => 'prompt',
                'provided_params' => array_keys($params)
            ]);
        }

        if (empty($params['prompt'])) {
            $this->logAndThrow('prompt parameter is required', [
                'method' => 'prompt',
                'provided_params' => array_keys($params)
            ]);
        }

        // Process variables in prompt if provided
        $prompt = $params['prompt'];
        if (!empty($params['variables']) && is_array($params['variables'])) {
            $prompt = $this->processVariables($prompt, $params['variables']);
        }

        // Build request data
        $requestData = [
            'model' => $params['model'],
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ]
        ];

        // Only add max_tokens if explicitly provided
        if (isset($params['max_tokens'])) {
            $requestData['max_tokens'] = $params['max_tokens'];
        }

        // Add optional parameters
        $optionalParams = ['temperature', 'top_p', 'system', 'stop_sequences', 'enable_search', 'reasoning_level', 'x_grok_conv_id', 'prompt_cache_key'];
        foreach ($optionalParams as $param) {
            if (isset($params[$param])) {
                $requestData[$param] = $params[$param];
            } elseif (isset($this->defaultOptions[$param])) {
                $requestData[$param] = $this->defaultOptions[$param];
            }
        }

        // Send request to middleware
        return $this->sendRequest('POST', '/api/prompt', $requestData);
    }

    /**
     * Send a prompt with one or more images
     * 
     * @param array $params Request parameters including 'prompt', 'model', and 'images'
     * @return array Standardised response
     * @throws Exception If request fails
     */
    public function promptWithImages(array $params): array
    {
        // Validate required parameters
        if (empty($params['model'])) {
            $this->logAndThrow('model parameter is required', [
                'method' => 'promptWithImages',
                'provided_params' => array_keys($params)
            ]);
        }

        if (empty($params['prompt'])) {
            $this->logAndThrow('prompt parameter is required', [
                'method' => 'promptWithImages',
                'provided_params' => array_keys($params)
            ]);
        }

        if (empty($params['images']) || !is_array($params['images'])) {
            $this->logAndThrow('images parameter must be a non-empty array', [
                'method' => 'promptWithImages',
                'provided_params' => array_keys($params),
                'images_provided' => isset($params['images']),
                'images_is_array' => isset($params['images']) ? is_array($params['images']) : false
            ]);
        }

        // Process images to content blocks
        $contentBlocks = [];
        
        // Add prompt as first content block
        $contentBlocks[] = [
            'type' => 'text',
            'text' => $params['prompt']
        ];

        // Process and add each image
        foreach ($params['images'] as $image) {
            try {
                $imageData = $this->processImage($image);
                $contentBlocks[] = [
                    'type' => 'image',
                    'source' => [
                        'type' => 'base64',
                        'media_type' => $imageData['media_type'] ?? $imageData['mime_type'] ?? 'image/jpeg',
                        'data' => $imageData['base64'] ?? $imageData['data'] ?? null
                    ]
                ];
                
                if (empty($contentBlocks[count($contentBlocks)-1]['source']['data'])) {
                    $this->logAndThrow('Invalid image data', [
                        'method' => 'promptWithImages',
                        'image_index' => count($contentBlocks) - 2,
                        'content_block_keys' => array_keys($contentBlocks[count($contentBlocks)-1])
                    ]);
                }
            } catch (Exception $e) {
                $this->logAndThrow('Failed to process image: ' . $e->getMessage(), [
                    'method' => 'promptWithImages',
                    'original_exception' => get_class($e),
                    'original_message' => $e->getMessage()
                ], 'Exception', 0, $e);
            }
        }

        // Build request data
        $requestData = [
            'model' => $params['model'],
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $contentBlocks
                ]
            ]
        ];

        // Only add max_tokens if explicitly provided
        if (isset($params['max_tokens'])) {
            $requestData['max_tokens'] = $params['max_tokens'];
        }

        // Add optional parameters
        $optionalParams = ['temperature', 'top_p', 'system', 'stop_sequences', 'enable_search', 'reasoning_level', 'x_grok_conv_id', 'prompt_cache_key'];
        foreach ($optionalParams as $param) {
            if (isset($params[$param])) {
                $requestData[$param] = $params[$param];
            } elseif (isset($this->defaultOptions[$param])) {
                $requestData[$param] = $this->defaultOptions[$param];
            }
        }

        // Send request
        return $this->sendRequest('POST', '/api/prompt', $requestData);
    }

    /**
     * Process an image file and return base64 encoded data with media type
     * 
     * @param string $imagePath Path to the image file
     * @param bool $asDataUrl Whether to return as a data URL or separate components
     * @return array Array with 'data' and 'media_type' keys (or 'url' if asDataUrl is true)
     * @throws Exception If image processing fails
     */
    private function processImage(string $imagePath, bool $asDataUrl = false): array
    {
        // Check if file exists
        if (!file_exists($imagePath)) {
            $this->logAndThrow("Image file not found: $imagePath", [
                'method' => 'processImage',
                'image_path' => $imagePath,
                'as_data_url' => $asDataUrl
            ]);
        }

        // Check file size (5MB limit)
        $fileSize = filesize($imagePath);
        if ($fileSize > 5 * 1024 * 1024) {
            $this->logAndThrow("Image file too large: $imagePath (max 5MB allowed)", [
                'method' => 'processImage',
                'image_path' => $imagePath,
                'file_size_bytes' => $fileSize,
                'max_size_bytes' => 5 * 1024 * 1024
            ]);
        }

        // Get file info
        $imageInfo = getimagesize($imagePath);
        if ($imageInfo === false) {
            $this->logAndThrow("Invalid image file: $imagePath", [
                'method' => 'processImage',
                'image_path' => $imagePath,
                'file_size_bytes' => $fileSize
            ]);
        }

        // Check image dimensions (8000x8000px limit)
        [$width, $height] = $imageInfo;
        if ($width > 8000 || $height > 8000) {
            $this->logAndThrow("Image dimensions too large: {$width}x{$height} (max 8000x8000 allowed)", [
            'method' => 'processImage',
            'image_path' => $imagePath,
            'width' => $width,
            'height' => $height,
            'max_dimension' => 8000
        ]);
        }

        // Map MIME types to supported media types
        $mimeType = $imageInfo['mime'];
        $supportedTypes = [
            'image/jpeg' => 'image/jpeg',
            'image/jpg' => 'image/jpeg',
            'image/png' => 'image/png',
            'image/gif' => 'image/gif',
            'image/webp' => 'image/webp'
        ];

        if (!isset($supportedTypes[$mimeType])) {
            $this->logAndThrow("Unsupported image format: $mimeType. Supported formats: JPEG, PNG, GIF, WebP", [
            'method' => 'processImage',
            'image_path' => $imagePath,
            'mime_type' => $mimeType,
            'supported_formats' => array_values($supportedTypes)
        ]);
        }

        // Read and encode image
        $imageData = file_get_contents($imagePath);
        if ($imageData === false) {
            $this->logAndThrow("Failed to read image file: $imagePath", [
            'method' => 'processImage',
            'image_path' => $imagePath,
            'file_size_bytes' => $fileSize
        ]);
        }

        $base64Data = base64_encode($imageData);
        
        // Return as data URL or separate components based on format preference
        if ($asDataUrl) {
            return [
                'url' => "data:{$supportedTypes[$mimeType]};base64,$base64Data"
            ];
        } else {
            return [
                'data' => $base64Data,
                'base64' => $base64Data, // Support both naming conventions
                'media_type' => $supportedTypes[$mimeType],
                'mime_type' => $supportedTypes[$mimeType] // Support both naming conventions
            ];
        }
    }

    /**
     * Send a structured data extraction prompt using the structured endpoint
     * 
     * @param string $prompt The user prompt
     * @param array $schema Schema of data to extract (field => description)
     * @param string $model Model to use
     * @param array $options Additional options
     * @return array Extracted structured data
     * @throws Exception If request fails
     */
    public function sendStructuredRequest(string $prompt, array $schema, string $model, array $options = []): array
    {
        // Store original default options
        $originalOptions = $this->defaultOptions;
        
        try {
            // Validate parameters
            if (empty($prompt)) {
                $this->logAndThrow('prompt parameter is required', [
            'method' => 'sendStructuredRequest',
            'provided_prompt' => $prompt
        ]);
            }

            if (empty($schema) || !is_array($schema)) {
                $this->logAndThrow('schema parameter is required and must be an array', [
            'method' => 'sendStructuredRequest',
            'schema_provided' => isset($schema),
            'schema_is_array' => is_array($schema)
        ]);
            }

            if (empty($model)) {
                $this->logAndThrow('model parameter is required', [
            'method' => 'sendStructuredRequest',
            'provided_model' => $model
        ]);
            }

            // Build request data
            $requestData = [
                'model' => $model,
                'prompt' => $prompt,
                'schema' => $schema,
                'options' => array_merge($this->defaultOptions, $options)
            ];

            // Send request to structured endpoint
            // Note: sendRequest automatically unwraps the 'data' field from the middleware response
            $response = $this->sendRequest('POST', '/api/structured', $requestData);
            $structuredData = $response['data'];

            // Verify all schema fields are present in the structured data
            foreach (array_keys($schema) as $field) {
                if (!array_key_exists($field, $structuredData)) {
                    $this->logAndThrow("Required field '$field' missing from structured response", [
            'method' => 'sendStructuredRequest',
            'missing_field' => $field,
            'available_fields' => array_keys($structuredData),
            'expected_fields' => array_keys($schema)
        ]);
                }
            }

            // Extract metadata from the response (some fields may not be present in unwrapped data)
            $requestTimeMs = $structuredData['request_time_ms'] ?? null;
            
            // Capture web search information from the full response before extracting data
            $webSearchUsed = $response['web_search_used'] ?? false;
            $webSearchNote = $response['web_search_note'] ?? null;
            $searchResults = $response['search_results'] ?? null;
            $searchMethod = $response['search_method'] ?? null;
            
            // Remove request_time_ms from structured data if present
            $cleanStructuredData = $structuredData;
            unset($cleanStructuredData['request_time_ms']);

            // Return the complete response with structured data and available metadata
            $result = [
                'success' => true,
                'structured_data' => $cleanStructuredData,
                'metadata' => [
                    'request_id' => null, // Not available in unwrapped response
                    'model_used' => $model,
                    'provider' => null, // Not available in unwrapped response
                    'structured_method' => 'structured', // Not available in unwrapped response
                    'schema_fields' => array_keys($schema),
                    'processing_time_ms' => $requestTimeMs
                ]
            ];
            
            // Add web search information if present
            if ($webSearchUsed || $webSearchNote !== null) {
                $result['metadata']['web_search_used'] = $webSearchUsed;
                if ($webSearchNote !== null) {
                    $result['metadata']['web_search_note'] = $webSearchNote;
                }
                if ($searchResults !== null) {
                    $result['search_results'] = $searchResults;
                    $result['metadata']['search_method'] = $searchMethod;
                }
            }
            
            return $result;
        } finally {
            // Always restore original options, even if an exception occurs
            $this->defaultOptions = $originalOptions;
            // Note: We don't clear the response cache here so that getLastCost() 
            // and related methods can access the response data from this call
        }
    }

    /**
     * Send a structured data extraction prompt with images using the structured endpoint
     * 
     * This method combines vision capabilities with structured data extraction,
     * allowing the AI to analyze images and extract structured information.
     * 
     * @param string $prompt The user prompt describing what to extract
     * @param array $images Array of image file paths to analyze
     * @param array $schema Schema of data to extract (field => description)
     * @param string $model Model to use
     * @param array $options Additional options
     * @return array Extracted structured data with image analysis
     * @throws Exception If request fails
     */
    public function sendStructuredRequestWithImages(string $prompt, array $images, array $schema, string $model, array $options = []): array
    {
        // Store original default options
        $originalOptions = $this->defaultOptions;
        
        try {
            // Validate parameters
            if (empty($prompt)) {
                $this->logAndThrow('prompt parameter is required', [
            'method' => 'sendStructuredRequest',
            'provided_prompt' => $prompt
        ]);
            }

            if (empty($images) || !is_array($images)) {
                $this->logAndThrow('images parameter must be a non-empty array', [
            'method' => 'sendStructuredRequestWithImages',
            'images_provided' => isset($images),
            'images_is_array' => is_array($images),
            'images_count' => is_array($images) ? count($images) : 0
        ]);
            }

            if (empty($schema) || !is_array($schema)) {
                $this->logAndThrow('schema parameter is required and must be an array', [
            'method' => 'sendStructuredRequest',
            'schema_provided' => isset($schema),
            'schema_is_array' => is_array($schema)
        ]);
            }

            if (empty($model)) {
                $this->logAndThrow('model parameter is required', [
            'method' => 'sendStructuredRequest',
            'provided_model' => $model
        ]);
            }

            // Process images to content blocks (similar to promptWithImages)
            $contentBlocks = [];
            
            // Add prompt as first content block
            $contentBlocks[] = [
                'type' => 'text',
                'text' => $prompt
            ];

            // Process and add each image
            foreach ($images as $image) {
                try {
                    $imageData = $this->processImage($image);
                    $contentBlocks[] = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'base64',
                            'media_type' => $imageData['media_type'] ?? $imageData['mime_type'] ?? 'image/jpeg',
                            'data' => $imageData['base64'] ?? $imageData['data'] ?? null
                        ]
                    ];
                    
                    if (empty($contentBlocks[count($contentBlocks)-1]['source']['data'])) {
                        $this->logAndThrow('Invalid image data', [
            'method' => 'sendStructuredRequestWithImages',
            'image_index' => array_search($image, $images)
        ]);
                    }
                } catch (Exception $e) {
                    $this->logAndThrow('Failed to process image: ' . $e->getMessage(), [
            'method' => 'sendStructuredRequestWithImages',
            'original_exception' => get_class($e),
            'original_message' => $e->getMessage(),
            'image_index' => array_search($image, $images)
        ], 'Exception', 0, $e);
                }
            }

            // Build request data for the new structured-with-images endpoint
            $requestData = [
                'model' => $model,
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => $contentBlocks
                    ]
                ],
                'schema' => $schema,
                'options' => array_merge($this->defaultOptions, $options)
            ];

            // Send request to new structured-with-images endpoint
            $response = $this->sendRequest('POST', '/api/structured-with-images', $requestData);
            $structuredData = $response['data'];

            // Verify all schema fields are present in the structured data
            foreach (array_keys($schema) as $field) {
                if (!array_key_exists($field, $structuredData)) {
                    $this->logAndThrow("Required field '$field' missing from structured response", [
            'method' => 'sendStructuredRequest',
            'missing_field' => $field,
            'available_fields' => array_keys($structuredData),
            'expected_fields' => array_keys($schema)
        ]);
                }
            }

            // Extract metadata from the response
            $requestTimeMs = $structuredData['request_time_ms'] ?? null;
            
            // Remove request_time_ms from structured data if present
            $cleanStructuredData = $structuredData;
            unset($cleanStructuredData['request_time_ms']);

            // Return the complete response with structured data and available metadata
            return [
                'success' => true,
                'structured_data' => $cleanStructuredData,
                'metadata' => [
                    'request_id' => null, // Not available in unwrapped response
                    'model_used' => $model,
                    'provider' => null, // Not available in unwrapped response
                    'structured_method' => 'structured-with-images',
                    'schema_fields' => array_keys($schema),
                    'processing_time_ms' => $requestTimeMs,
                    'image_count' => count($images)
                ]
            ];
        } finally {
            // Always restore original options, even if an exception occurs
            $this->defaultOptions = $originalOptions;
        }
    }

    /**
     * Generate images using AI image generation models
     * 
     * This method supports generating images from text prompts using AI models like OpenAI's gpt-image-1.
     * Can include reference images for style or content guidance.
     * 
     * @param string $prompt Text prompt describing the image to generate
     * @param string $model Model to use for image generation (e.g., 'gpt-image-1')
     * @param array $options Additional options
     * @return array Response with generated images and metadata
     * @throws Exception If request fails
     */
    public function generateImage(string $prompt, string $model, array $options = []): array
    {
        $requestData = [
            'model' => $model,
            'prompt' => $prompt
        ];
        
        // Add optional parameters if provided
        if (isset($options['size'])) {
            $requestData['size'] = $options['size'];
        }
        
        if (isset($options['quality'])) {
            $requestData['quality'] = $options['quality'];
        }
        
        if (isset($options['output_format'])) {
            $requestData['output_format'] = $options['output_format'];
        }
        
        if (isset($options['background'])) {
            $requestData['background'] = $options['background'];
        }
        
        if (isset($options['n'])) {
            $requestData['n'] = $options['n'];
        }

        if (isset($options['output_compression'])) {
            $requestData['output_compression'] = $options['output_compression'];
        }

        if (isset($options['moderation'])) {
            $requestData['moderation'] = $options['moderation'];
        }

        if (isset($options['style'])) {
            $requestData['style'] = $options['style'];
        }
        
        // Handle reference images if provided
        if (isset($options['reference_images'])) {
            $referenceImages = [];
            
            foreach ((array)$options['reference_images'] as $imagePath) {
                if (is_string($imagePath)) {
                    // Load image from file path
                    if (!file_exists($imagePath)) {
                        $this->logAndThrow("Reference image not found: {$imagePath}", [
            'method' => 'generateImage',
            'image_path' => $imagePath,
            'reference_images_count' => count($referenceImages ?? [])
        ]);
                    }
                    
                    $imageData = file_get_contents($imagePath);
                    $mimeType = mime_content_type($imagePath);
                    
                    $referenceImages[] = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'base64',
                            'media_type' => $mimeType,
                            'data' => base64_encode($imageData)
                        ]
                    ];
                } elseif (is_array($imagePath) && isset($imagePath['type']) && $imagePath['type'] === 'image') {
                    // Already formatted image data
                    $referenceImages[] = $imagePath;
                }
            }
            
            $requestData['reference_images'] = $referenceImages;
        }
        
        $response = $this->sendRequest('POST', '/api/generate-image', $requestData);
        
        // Store token usage and cost for later retrieval
        if (isset($response['tokens'])) {
            $this->lastTokens = $response['tokens'];
        }
        
        if (isset($response['cost'])) {
            $this->lastCost = $response['cost'];
        }
        
        // Check if there was an error in the response
        if (isset($response['error'])) {
            $this->logAndThrow($response['error'], [
            'method' => 'generateImage',
            'response_keys' => array_keys($response),
            'model' => $model,
            'prompt_length' => strlen($prompt)
        ]);
        }
        
        // Check if images array is empty or missing
        if (!isset($response['images']) || empty($response['images'])) {
            $this->logAndThrow('No images were generated', [
            'method' => 'generateImage',
            'response_keys' => array_keys($response),
            'images_key_exists' => isset($response['images']),
            'images_empty' => isset($response['images']) ? empty($response['images']) : true
        ]);
        }
        
        return $response;
    }

    /**
     * Get available models from the middleware
     * 
     * @param string|null $provider Optional provider filter (e.g., 'claude', 'openai')
     * @return array List of available models with pricing
     * @throws Exception If request fails
     */
    public function getModels(?string $provider = null): array
    {
        $endpoint = '/api/models';
        
        // Add provider filter if specified
        if ($provider !== null) {
            $endpoint .= '?provider=' . urlencode($provider);
        }
        
        return $this->sendRequest('GET', $endpoint);
    }

    /**
     * Get usage statistics for the current API key
     * 
     * @return array Usage statistics
     * @throws Exception If request fails
     */
    public function getUsage(): array
    {
        return $this->sendRequest('GET', '/api/usage');
    }

    /**
     * Request a trial API key for this domain
     * 
     * This method requests a trial API key from the middleware without requiring
     * an existing API key. The middleware will uniquely identify the requesting
     * domain/server and either return an existing trial key or create a new one.
     * 
     * Anti-spoofing measures:
     * - Sends client domain via multiple methods (Referer header, request body)
     * - Creates server fingerprint based on multiple request characteristics
     * - Implements rate limiting per IP, domain, and fingerprint
     * - Tracks all attempts in database for abuse monitoring
     * 
     * @return array Trial key information including api_key, domain, credit_balance, etc.
     * @throws Exception If request fails or rate limits are exceeded
     */
    public function requestTrialKey(): array
    {
        // Determine the client domain from available sources
        $clientDomain = $this->determineClientDomain();
        
        // Log the trial key request
        self::info("Requesting trial API key", [
            'middleware_url' => $this->middlewareUrl,
            'client_domain' => $clientDomain
        ]);
        
        try {
            // Send request WITHOUT using existing API key since we're requesting one
            // We need to bypass the normal sendRequest method which adds Authorization header
            $url = $this->middlewareUrl . '/api/request-trial-key';
            
            // Prepare headers without Authorization but with domain information
            $headers = [
                'Content-Type: application/json',
                'User-Agent: AIApiClient/1.0.0 PHP/' . PHP_VERSION . ' (TrialKeyRequest)',
                'Referer: https://' . $clientDomain . '/', // Primary method for domain identification
                'X-Client-Domain: ' . $clientDomain, // Backup method
                'X-Requested-With: XMLHttpRequest' // Indicate this is an API request
            ];
            
            // Prepare request body with domain information as backup
            $requestBody = [
                'client_domain' => $clientDomain,
                'request_source' => 'aiapi_client',
                'client_version' => '1.0.0'
            ];
            
            // Initialize cURL
            $curl = curl_init();
            
            // Configure cURL options
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_POSTFIELDS => json_encode($requestBody)
            ]);
            
            // Execute request
            $startTime = microtime(true);
            $response = curl_exec($curl);
            $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $requestTime = round((microtime(true) - $startTime) * 1000);
            
            // Check for cURL errors
            if (curl_errno($curl)) {
                $error = curl_error($curl);
                curl_close($curl);
                
                self::error("Trial key request failed", [
                    'url' => $url,
                    'client_domain' => $clientDomain,
                    'error' => $error,
                    'curl_errno' => curl_errno($curl)
                ]);
                
                throw new Exception("Trial key request failed: $error");
            }
            
            curl_close($curl);
            
            // Cache raw response
            $this->lastRawResponse = [
                'url' => $url,
                'method' => 'POST',
                'http_code' => $httpCode,
                'request_time_ms' => $requestTime,
                'raw_body' => $response,
                'request_data' => $requestBody,
                'timestamp' => date('Y-m-d H:i:s')
            ];
            $this->lastRequestTime = $startTime;
            
            // Parse JSON response
            if ($response === false) {
                self::error("Empty response received for trial key request", [
                    'url' => $url,
                    'client_domain' => $clientDomain
                ]);
                throw new Exception('Empty response from middleware');
            }
            
            $responseData = json_decode($response, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errorMsg = 'Invalid JSON response: ' . json_last_error_msg();
                
                $logContext = [
                    'url' => $url,
                    'client_domain' => $clientDomain,
                    'http_code' => $httpCode,
                    'json_error' => json_last_error_msg()
                ];
                
                if ($this->debug) {
                    $responseSample = $response;
                    $logContext['response_preview'] = $responseSample;
                }
                
                self::error("Invalid JSON response for trial key request", $logContext);
                throw new Exception($errorMsg);
            }
            
            // Handle HTTP errors
            if ($httpCode >= 400) {
                $errorMessage = $responseData['error'] ?? "HTTP $httpCode error";
                $errorDetails = $responseData['details'] ?? $responseData['error_details'] ?? '';
                
                if ($errorDetails) {
                    $errorMessage .= ": $errorDetails";
                }
                
                self::error("HTTP error in trial key request", [
                    'url' => $url,
                    'client_domain' => $clientDomain,
                    'http_code' => $httpCode,
                    'error' => $errorMessage,
                    'details' => $errorDetails
                ]);
                
                throw new Exception($errorMessage);
            }
            
            // Cache standardized response
            $standardizedResponse = [
                'http_code' => $httpCode,
                'data' => $responseData
            ];
            $standardizedResponse['data']['client_request_time_ms'] = $requestTime;
            $this->lastResponse = $standardizedResponse;
            
            // Log successful trial key request
            $isExisting = $responseData['is_existing'] ?? false;
            self::info("Trial key request successful", [
                'url' => $url,
                'client_domain' => $clientDomain,
                'http_code' => $httpCode,
                'request_time_ms' => $requestTime,
                'returned_domain' => $responseData['domain'] ?? 'unknown',
                'is_existing' => $isExisting,
                'api_key_preview' => isset($responseData['api_key']) ? substr($responseData['api_key'], 0, 10) . '...' : 'none'
            ]);
            
            // Return just the data portion
            return $responseData;
            
        } catch (Exception $e) {
            self::error("Trial key request failed", [
                'middleware_url' => $this->middlewareUrl,
                'client_domain' => $clientDomain,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Determine the client domain from available sources
     * 
     * @return string Client domain name
     */
    private function determineClientDomain(): string
    {
        // Method 1: Check SERVER variables (most reliable for web requests)
        if (isset($_SERVER['HTTP_HOST']) && !empty($_SERVER['HTTP_HOST'])) {
            $domain = $_SERVER['HTTP_HOST'];
            // Remove port if present
            if (strpos($domain, ':') !== false) {
                $domain = explode(':', $domain)[0];
            }
            return strtolower(trim($domain));
        }
        
        // Method 2: Check SERVER_NAME
        if (isset($_SERVER['SERVER_NAME']) && !empty($_SERVER['SERVER_NAME'])) {
            return strtolower(trim($_SERVER['SERVER_NAME']));
        }
        
        // Method 3: Extract from REQUEST_URI if it contains domain info
        if (isset($_SERVER['REQUEST_URI']) && !empty($_SERVER['REQUEST_URI'])) {
            $uri = $_SERVER['REQUEST_URI'];
            if (preg_match('/\/\/([^\/]+)/', $uri, $matches)) {
                return strtolower(trim($matches[1]));
            }
        }
        
        // Method 4: Use a default based on the environment
        if (isset($_SERVER['DOCUMENT_ROOT']) && strpos($_SERVER['DOCUMENT_ROOT'], 'localhost') !== false) {
            return 'localhost';
        }
        
        // Fallback: Create a unique identifier based on the server environment
        $serverSignature = '';
        if (isset($_SERVER['DOCUMENT_ROOT'])) {
            $serverSignature .= basename($_SERVER['DOCUMENT_ROOT']);
        }
        if (isset($_SERVER['SCRIPT_NAME'])) {
            $serverSignature .= '-' . basename(dirname($_SERVER['SCRIPT_NAME']));
        }
        
        return !empty($serverSignature) ? 'client-' . $serverSignature : 'unknown-client';
    }

    /**
     * Estimate cost for a prompt without sending it
     * 
     * @param array $params Request parameters for estimation
     * @return array Cost estimation
     * @throws Exception If estimation fails
     */
    public function estimateCost(array $params): array
    {
        if (empty($params['model']) || empty($params['prompt'])) {
            $this->logAndThrow('model and prompt parameters are required for cost estimation', [
            'method' => 'estimateCost',
            'provided_params' => array_keys($params),
            'model_provided' => !empty($params['model']),
            'prompt_provided' => !empty($params['prompt'])
        ]);
        }

        $estimationData = [
            'model' => $params['model'],
            'prompt' => $params['prompt'],
            'estimated_output_tokens' => $params['estimated_output_tokens'] ?? 1000
        ];

        if (!empty($params['variables'])) {
            $estimationData['prompt'] = $this->processVariables($estimationData['prompt'], $params['variables']);
        }

        return $this->sendRequest('POST', '/api/estimate-cost', $estimationData);
    }

    /**
     * Process variables in prompt template
     * 
     * @param string $prompt Prompt template with {variable} placeholders
     * @param array $variables Key-value pairs for variable substitution
     * @return string Processed prompt with variables replaced
     */
    private function processVariables(string $prompt, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $placeholder = '{' . $key . '}';
            $prompt = str_replace($placeholder, (string) $value, $prompt);
        }

        return $prompt;
    }

    /**
     * Send HTTP request to middleware
     * 
     * @param string $method HTTP method (GET, POST, etc.)
     * @param string $endpoint API endpoint path
     * @param array $data Request data for POST requests
     * @return array Response data
     * @throws Exception If request fails
     */
    private function sendRequest(string $method, string $endpoint, array $data = []): array
    {
        $url = $this->middlewareUrl . $endpoint;
        
        // Log request
        self::info("Sending request", [
            'method' => $method,
            'endpoint' => $endpoint,
            'url' => $url,
            'data' => $data
        ]);
        
        // Initialise cURL
        $curl = curl_init();
        
        // Prepare headers
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
            'User-Agent: AIApiClient/1.0.0 PHP/' . PHP_VERSION
        ];

        // Configure cURL options
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        // Add request data for POST requests
        if ($method === 'POST' && !empty($data)) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
        }

        // Execute request
        $startTime = microtime(true);
        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $requestTime = round((microtime(true) - $startTime) * 1000); // milliseconds

        // Check for cURL errors
        if (curl_errno($curl)) {
            $error = curl_error($curl);
            curl_close($curl);
            
            // Log error
            self::error("Request failed", [
                'method' => $method,
                'endpoint' => $endpoint,
                'url' => $url,
                'error' => $error,
                'curl_errno' => curl_errno($curl)
            ]);
            
            throw new Exception("Request failed: $error");
        }

        curl_close($curl);

        // Parse JSON response
        if ($response === false) {
            self::error("Empty response received", [
                'method' => $method,
                'endpoint' => $endpoint,
                'url' => $url
            ]);
            throw new Exception('Empty response from middleware');
        }

        // Cache raw response data
        $this->lastRawResponse = [
            'url' => $url,
            'method' => $method,
            'http_code' => $httpCode,
            'request_time_ms' => $requestTime,
            'raw_body' => $response,
            'request_data' => $data,
            'timestamp' => date('Y-m-d H:i:s')
        ];
        $this->lastRequestTime = $startTime;

        // Try to parse JSON response
        $responseData = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $errorMsg = 'Invalid JSON response: ' . json_last_error_msg();
            
            // Log error with debug details if enabled
            $logContext = [
                'method' => $method,
                'endpoint' => $endpoint,
                'url' => $url,
                'http_code' => $httpCode,
                'json_error' => json_last_error_msg(),
                'response_length' => strlen($response),
                'response_preview' => substr($response, 0, 1000), // Always include first 1000 chars for debugging
                'response_full' => strlen($response) <= 5000 ? $response : '(truncated - too large)'
            ];
            
            self::error("Invalid JSON response", $logContext);
            
            // Also log to PHP error log for easier debugging
            error_log("AIApiClient JSON Parse Error: " . json_encode($logContext));
            
            throw new Exception($errorMsg);
        }

        // Handle HTTP errors
        if ($httpCode >= 400) {
            $errorMessage = $responseData['error'] ?? "HTTP $httpCode error";
            $errorDetails = $responseData['details'] ?? $responseData['error_details'] ?? '';
            
            if ($errorDetails) {
                $errorMessage .= ": $errorDetails";
            }
            
            // Handle rate limiting specifically
            if ($httpCode === 429) {
                $retryAfter = $this->extractRetryAfter($responseData);
                $rateLimitInfo = [
                    'retry_after' => $retryAfter,
                    'error_message' => $errorMessage,
                    'response_data' => $responseData,
                    'http_code' => $httpCode
                ];
                
                // Log rate limit error
                self::warning("Rate limit encountered", [
                    'method' => $method,
                    'endpoint' => $endpoint,
                    'url' => $url,
                    'retry_after' => $retryAfter,
                    'error' => $errorMessage
                ]);
                
                throw new AIApiRateLimitException($errorMessage, $retryAfter, $rateLimitInfo);
            }
            
            // Log other errors
            self::error("HTTP error response", [
                'method' => $method,
                'endpoint' => $endpoint,
                'url' => $url,
                'http_code' => $httpCode,
                'error' => $errorMessage,
                'details' => $errorDetails
            ]);
            
            throw new Exception($errorMessage);
        }

        // Log successful response
        self::info("Request successful", [
            'method' => $method,
            'endpoint' => $endpoint,
            'url' => $url,
            'http_code' => $httpCode,
            'request_time_ms' => $requestTime
        ]);

        // Reconstruct the standardised response format for internal caching
        // The middleware sends only the data portion, but we need to restore the full structure
        $standardisedResponse = [
            'http_code' => $httpCode,
            'data' => $responseData
        ];
        
        // Add client request timing to the data
        $standardisedResponse['data']['client_request_time_ms'] = $requestTime;
        
        // Cache the complete standardised response structure for retrieval methods
        $this->lastResponse = $standardisedResponse;

        // Return just the data portion for backward compatibility with method calls
        return $responseData;
    }

    /**
     * Extract retry-after value from rate limit response
     * 
     * @param array $responseData Response data from middleware
     * @return int Retry-after seconds (0 if not found)
     */
    private function extractRetryAfter(array $responseData): int
    {
        // Check for retry_after field in response
        if (isset($responseData['retry_after'])) {
            return (int) $responseData['retry_after'];
        }
        
        // Check for rate_limit_info with retry details
        if (isset($responseData['rate_limit_info']['retry_after'])) {
            return (int) $responseData['rate_limit_info']['retry_after'];
        }
        
        // Check for cooldown_seconds in response
        if (isset($responseData['cooldown_seconds'])) {
            return (int) $responseData['cooldown_seconds'];
        }
        
        // Check error message for retry information
        $errorMessage = $responseData['error'] ?? '';
        if (preg_match('/try again in (\d+) seconds?/i', $errorMessage, $matches)) {
            return (int) $matches[1];
        }
        if (preg_match('/retry after (\d+) seconds?/i', $errorMessage, $matches)) {
            return (int) $matches[1];
        }
        
        // Default to 60 seconds if no specific retry time found
        return 60;
    }

    /**
     * Set default options for all requests
     * 
     * @param array $options Default options to merge with request parameters
     * @return void
     */
    public function setDefaultOptions(array $options): void
    {
        $this->defaultOptions = array_merge($this->defaultOptions, $options);
    }

    /**
     * Get current default options
     * 
     * @return array Current default options
     */
    public function getDefaultOptions(): array
    {
        return $this->defaultOptions;
    }

    /**
     * Update the API key
     * 
     * @param string $apiKey New API key
     * @return void
     * @throws Exception If API key is invalid
     */
    public function setApiKey(string $apiKey): void
    {
        if (empty($apiKey)) {
            $this->logAndThrow('API key cannot be empty', [
            'method' => 'setApiKey'
        ]);
        }

        $this->apiKey = $apiKey;
    }

    /**
     * Update the middleware URL
     * 
     * @param string $url New middleware URL
     * @return void
     * @throws Exception If URL is invalid
     */
    public function setMiddlewareUrl(string $url): void
    {
        if (empty($url)) {
            $this->logAndThrow('Middleware URL cannot be empty', [
            'method' => 'setMiddlewareUrl'
        ]);
        }

        $this->middlewareUrl = rtrim($url, '/');
    }

    /**
     * Get the current middleware URL
     * 
     * @return string Current middleware URL
     */
    public function getMiddlewareUrl(): string
    {
        return $this->middlewareUrl;
    }

    /**
     * Set request timeout
     * 
     * @param int $timeout Timeout in seconds
     * @return void
     * @throws Exception If timeout is invalid
     */
    public function setTimeout(int $timeout): void
    {
        if ($timeout <= 0) {
            $this->logAndThrow('Timeout must be greater than 0', [
            'method' => 'setTimeout',
            'provided_timeout' => $timeout
        ]);
        }

        $this->timeout = $timeout;
    }

    /**
     * Test connection to middleware
     * 
     * @return array Connection test results
     * @throws Exception If connection test fails
     */
    public function testConnection(): array
    {
        try {
            $startTime = microtime(true);
            $response = $this->sendRequest('GET', '/api/health');
            $responseTime = round((microtime(true) - $startTime) * 1000);

            return [
                'status' => 'connected',
                'response_time_ms' => $responseTime,
                'middleware_version' => $response['version'] ?? 'unknown',
                'timestamp' => date('Y-m-d H:i:s')
            ];
        } catch (Exception $e) {
            return [
                'status' => 'failed',
                'error' => $e->getMessage(),
                'timestamp' => date('Y-m-d H:i:s')
            ];
        }
    }

    /**
     * Get system configuration settings including timeout values
     * 
     * This method retrieves system configuration from the middleware,
     * particularly useful for getting timeout settings for client UI progress indicators.
     * 
     * @return array System configuration data including timeout settings
     * @throws Exception If request fails
     */
    public function getSystemConfiguration(): array
    {
        try {
            $response = $this->sendRequest('GET', '/api/system-config');
            
            if (!$response['success']) {
                throw new Exception($response['error'] ?? 'Failed to fetch system configuration');
            }
            
            self::info("System configuration retrieved", [
                'config_keys' => array_keys($response['config'] ?? []),
                'timeouts' => $response['config']['timeouts'] ?? []
            ]);
            
            return $response;
            
        } catch (Exception $e) {
            self::error("Failed to get system configuration", [
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Get the cheapest model for a specific provider
     * 
     * This is a helper method to find the most cost-effective model for a given provider,
     * useful for testing or when cost is the primary concern.
     * 
     * @param string $provider Provider key (e.g., 'claude', 'openai')
     * @param array $filters Optional filters to apply when selecting models:
     *                      - 'supports_vision' => bool: Whether model needs vision capabilities
     *                      - 'min_context_window' => int: Minimum context window size
     *                      - 'min_output_tokens' => int: Minimum output token limit
     * @return string|null Model key of cheapest model, or null if no models available
     * @throws Exception If request fails
     */
    public function getCheapestModel(string $provider, array $filters = []): ?string
    {
        $models = $this->getModels($provider);
        
        if (empty($models['models'])) {
            return null;
        }
        
        $cheapestModel = null;
        $lowestCost = PHP_FLOAT_MAX;
        
        foreach ($models['models'] as $model) {
            // Apply filters
            if (isset($filters['supports_vision']) && $model['supports_vision'] !== $filters['supports_vision']) {
                continue;
            }
            
            if (isset($filters['min_context_window']) && $model['context_window'] < $filters['min_context_window']) {
                continue;
            }
            
            if (isset($filters['min_output_tokens']) && $model['max_output_tokens'] < $filters['min_output_tokens']) {
                continue;
            }
            
            // Calculate total cost per token (input + output)
            $totalCost = $model['pricing']['input_per_mtok'] + $model['pricing']['output_per_mtok'];
            
            // Update if this is the cheapest model so far
            if ($totalCost < $lowestCost) {
                $lowestCost = $totalCost;
                $cheapestModel = $model['model'];
            }
        }
        
        return $cheapestModel;
    }

    /**
     * Get all available providers
     * 
     * @return array List of available providers
     * @throws Exception If request fails
     */
    public function getProviders(): array
    {
        $models = $this->getModels();
        $providers = [];
        
        foreach ($models['models'] as $model) {
            if (!in_array($model['provider'], $providers)) {
                $providers[] = $model['provider'];
            }
        }
        
        return $providers;
    }

    /**
     * Get the complete response data from the last API call
     * 
     * This includes all metadata, cost information, token usage, and timing data
     * from the most recent request to any endpoint.
     * 
     * @return array|null Complete response data, or null if no requests have been made
     */
    public function getLastResponse(): ?array
    {
        return $this->lastResponse;
    }

    /**
     * Get the raw response data from the last API call
     * 
     * This includes the raw HTTP response body, headers, status codes, and request details
     * useful for debugging and detailed analysis.
     * 
     * @return array|null Raw response data, or null if no requests have been made
     */
    public function getLastRawResponse(): ?array
    {
        return $this->lastRawResponse;
    }

    /**
     * Get cost information from the last API call that incurred costs
     * 
     * @return array|null Cost breakdown including input, output, and total costs, or null if no cost data available
     */
    public function getLastCost(): ?array
    {
        if (!$this->lastResponse) {
            return null;
        }

        // Extract data from the standardised response structure
        $data = isset($this->lastResponse['data']) ? $this->lastResponse['data'] : $this->lastResponse;
        
        if (!isset($data['cost'])) {
            return null;
        }

        $costData = $data['cost'];
        
        // Add cost summary if available
        $result = $costData;
        if (isset($data['cost_summary'])) {
            $result['summary'] = $data['cost_summary'];
        }

        return $result;
    }

    /**
     * Get token usage information from the last API call
     * 
     * @return array|null Token usage breakdown including input, output, cached, and total tokens
     */
    public function getLastTokens(): ?array
    {
        if (!$this->lastResponse) {
            return null;
        }

        // Extract data from the standardised response structure
        $data = isset($this->lastResponse['data']) ? $this->lastResponse['data'] : $this->lastResponse;
        
        if (!isset($data['tokens'])) {
            return null;
        }

        $tokenData = $data['tokens'];
        
        // Add token summary if available
        $result = $tokenData;
        if (isset($data['token_summary'])) {
            $result['summary'] = $data['token_summary'];
        }

        return $result;
    }

    /**
     * Get timing information from the last API call
     * 
     * @return array|null Timing breakdown including server processing time and client request time
     */
    public function getLastTiming(): ?array
    {
        if (!$this->lastResponse) {
            return null;
        }

        // Extract data from the standardised response structure
        $data = isset($this->lastResponse['data']) ? $this->lastResponse['data'] : $this->lastResponse;
        
        $timing = [];
        
        // Server processing time
        if (isset($data['server_time_ms'])) {
            $timing['server_time_ms'] = $data['server_time_ms'];
        }
        
        // Processing time (from middleware handlers)
        if (isset($data['processing_time_ms'])) {
            $timing['processing_time_ms'] = $data['processing_time_ms'];
        }
        
        // Client request time
        if (isset($data['client_request_time_ms'])) {
            $timing['client_request_time_ms'] = $data['client_request_time_ms'];
        }
        
        // Total time (client + server)
        if (isset($timing['client_request_time_ms']) && isset($timing['server_time_ms'])) {
            $timing['total_time_ms'] = $timing['client_request_time_ms'];
        }
        
        return empty($timing) ? null : $timing;
    }

    /**
     * Get metadata from the last API call
     * 
     * @return array|null Response metadata including endpoint, model used, provider, request ID, etc.
     */
    public function getLastMetadata(): ?array
    {
        if (!$this->lastResponse) {
            return null;
        }

        // Extract data from the standardised response structure
        $data = isset($this->lastResponse['data']) ? $this->lastResponse['data'] : $this->lastResponse;
        $metadata = [];
        
        // Standard metadata fields
        $metadataFields = [
            'endpoint',
            'model_used', 
            'provider',
            'request_id',
            'timestamp',
            'success',
            'stop_reason',
            'response_id',
            'http_code'
        ];
        
        foreach ($metadataFields as $field) {
            if (isset($data[$field])) {
                $metadata[$field] = $data[$field];
            }
        }
        
        // Add structured generation specific metadata
        if (isset($data['structured_method'])) {
            $metadata['structured_method'] = $data['structured_method'];
        }
        
        if (isset($data['schema_fields'])) {
            $metadata['schema_fields'] = $data['schema_fields'];
        }

        return empty($metadata) ? null : $metadata;
    }

    /**
     * Get a summary of the last API call
     * 
     * This provides a concise overview combining the most important information
     * from cost, tokens, timing, and metadata.
     * 
     * @return array|null Summary of the last API call, or null if no requests have been made
     */
    public function getLastSummary(): ?array
    {
        if (!$this->lastResponse) {
            return null;
        }

        // Extract data from the standardised response structure
        $data = isset($this->lastResponse['data']) ? $this->lastResponse['data'] : $this->lastResponse;
        
        $summary = [
            'endpoint' => $data['endpoint'] ?? 'unknown',
            'success' => $data['success'] ?? false,
            'timestamp' => $data['timestamp'] ?? null
        ];
        
        // Add cost summary
        if (isset($data['cost_summary'])) {
            $summary['cost_usd'] = $data['cost_summary']['total_usd'];
        } elseif (isset($data['cost']['total_usd'])) {
            $summary['cost_usd'] = $data['cost']['total_usd'];
        }
        
        // Add token summary
        if (isset($data['token_summary'])) {
            $summary['tokens'] = $data['token_summary']['total'];
        } elseif (isset($data['tokens']['total'])) {
            $summary['tokens'] = $data['tokens']['total'];
        }
        
        // Add timing summary
        if (isset($data['processing_time_ms'])) {
            $summary['processing_time_ms'] = $data['processing_time_ms'];
        }
        
        // Add model info
        if (isset($data['model_used'])) {
            $summary['model'] = $data['model_used'];
        }
        
        if (isset($data['provider'])) {
            $summary['provider'] = $data['provider'];
        }

        return $summary;
    }

    /**
     * Get credit balance information from the last API call
     * 
     * @return array|null Credit balance information including current balance and currency
     */
    public function getLastCreditBalance(): ?array
    {
        if (!$this->lastResponse) {
            return null;
        }

        // Extract data from the standardised response structure
        $data = isset($this->lastResponse['data']) ? $this->lastResponse['data'] : $this->lastResponse;
        
        if (!isset($data['credit_balance'])) {
            return null;
        }

        return $data['credit_balance'];
    }

    /**
     * Clear cached response data
     * 
     * This clears all cached response data from the last API call.
     * Useful for memory management or when you want to ensure fresh data.
     * 
     * @return void
     */
    public function clearResponseCache(): void
    {
        $this->lastResponse = null;
        $this->lastRawResponse = null;
        $this->lastRequestTime = null;
        $this->lastTokens = null;
        $this->lastCost = null;
    }

    /**
     * Generate embeddings for text input
     * 
     * Sends text(s) to the embeddings API to generate vector representations
     * that can be used for semantic similarity, clustering, and search.
     * 
     * @param array $params Embedding parameters:
     *   - input: string|array - Text(s) to embed (up to 2048 items)
     *   - model: string - Embedding model (default: text-embedding-3-small)
     *     OpenAI models: text-embedding-3-small, text-embedding-3-large
     *     Google models: gemini-embedding-001
     *   - dimensions: int|null - Output dimensions (optional)
     *     OpenAI: 256-3072 (default 1536 for small, 3072 for large)
     *     Google: 128-3072 (recommended: 768, 1536, 3072)
     *   - task_type: string|null - Task type for Google embeddings (optional)
     *     Values: SEMANTIC_SIMILARITY, CLASSIFICATION, CLUSTERING,
     *             RETRIEVAL_DOCUMENT, RETRIEVAL_QUERY, QUESTION_ANSWERING,
     *             FACT_VERIFICATION, CODE_RETRIEVAL_QUERY
     *   - title: string|null - Title for Google RETRIEVAL_DOCUMENT task (optional)
     * @return array Response with embeddings and metadata
     * @throws Exception If request fails
     */
    public function embeddings(array $params): array
    {
        // Validate required parameters
        if (empty($params['input'])) {
            $this->logAndThrow('input parameter is required for embeddings', [
                'method' => 'embeddings',
                'provided_params' => array_keys($params)
            ]);
        }

        // Build request data
        $requestData = [
            'input' => $params['input'],
            'model' => $params['model'] ?? 'text-embedding-3-small'
        ];

        // Add optional dimensions
        if (isset($params['dimensions'])) {
            $requestData['dimensions'] = (int) $params['dimensions'];
        }
        
        // Add Google-specific parameters
        if (isset($params['task_type'])) {
            $requestData['task_type'] = $params['task_type'];
        }
        if (isset($params['title'])) {
            $requestData['title'] = $params['title'];
        }

        // Send request to embeddings endpoint
        $response = $this->sendRequest('POST', '/api/embeddings', $requestData);

        // Extract structured response data
        return [
            'embeddings' => $response['embeddings'] ?? [],
            'model_used' => $response['model_used'] ?? $requestData['model'],
            'provider' => $response['provider'] ?? 'openai',
            'dimensions' => $response['dimensions'] ?? 0,
            'tokens' => $response['tokens'] ?? [],
            'cost' => $response['cost'] ?? [],
            'processing_time_ms' => $response['processing_time_ms'] ?? 0,
            'embedding_count' => $response['embedding_count'] ?? count($response['embeddings'] ?? [])
        ];
    }

    /**
     * Calculate cosine similarity between two embedding vectors
     * 
     * Cosine similarity measures the angle between two vectors, returning
     * a value between -1 (opposite) and 1 (identical). A value of 0 indicates
     * orthogonal (unrelated) vectors.
     * 
     * @param array $vec1 First embedding vector
     * @param array $vec2 Second embedding vector
     * @return float Similarity score between -1 and 1
     * @throws Exception If vectors have different dimensions
     */
    public static function cosineSimilarity(array $vec1, array $vec2): float
    {
        if (count($vec1) !== count($vec2)) {
            throw new Exception('Vectors must have the same dimensions');
        }

        $dotProduct = 0.0;
        $norm1 = 0.0;
        $norm2 = 0.0;

        for ($i = 0, $len = count($vec1); $i < $len; $i++) {
            $dotProduct += $vec1[$i] * $vec2[$i];
            $norm1 += $vec1[$i] * $vec1[$i];
            $norm2 += $vec2[$i] * $vec2[$i];
        }

        $denominator = sqrt($norm1) * sqrt($norm2);
        
        if ($denominator == 0) {
            return 0.0;
        }

        return $dotProduct / $denominator;
    }

    /**
     * Find similar items from a collection of embeddings
     * 
     * Compares a query embedding against a collection and returns items
     * that exceed the similarity threshold, sorted by similarity score.
     * 
     * @param array $queryEmbedding The embedding to compare against
     * @param array $collection Array of items with embeddings:
     *   Each item should have 'id' and 'embedding' keys
     *   Additional keys will be preserved in results
     * @param float $threshold Minimum similarity score (0-1), default 0.8
     * @param int $limit Maximum number of results to return, default 10
     * @return array Sorted array of similar items with 'similarity' scores
     */
    public static function findSimilar(
        array $queryEmbedding, 
        array $collection, 
        float $threshold = 0.8, 
        int $limit = 10
    ): array {
        $results = [];

        foreach ($collection as $item) {
            if (!isset($item['embedding'])) {
                continue;
            }

            $similarity = self::cosineSimilarity($queryEmbedding, $item['embedding']);
            
            if ($similarity >= $threshold) {
                $result = $item;
                $result['similarity'] = round($similarity, 6);
                unset($result['embedding']); // Don't include embedding in results
                $results[] = $result;
            }
        }

        // Sort by similarity descending
        usort($results, function($a, $b) {
            return $b['similarity'] <=> $a['similarity'];
        });

        return array_slice($results, 0, $limit);
    }

    /**
     * Calculate pairwise similarity matrix for a set of embeddings
     * 
     * Creates an NxN matrix where matrix[i][j] contains the similarity
     * between embedding i and embedding j.
     * 
     * @param array $embeddings Array of embedding vectors
     * @return array 2D similarity matrix
     */
    public static function similarityMatrix(array $embeddings): array
    {
        $n = count($embeddings);
        $matrix = [];

        for ($i = 0; $i < $n; $i++) {
            $matrix[$i] = [];
            for ($j = 0; $j < $n; $j++) {
                if ($i === $j) {
                    $matrix[$i][$j] = 1.0;
                } elseif ($j < $i) {
                    // Use already calculated value (matrix is symmetric)
                    $matrix[$i][$j] = $matrix[$j][$i];
                } else {
                    $matrix[$i][$j] = round(self::cosineSimilarity($embeddings[$i], $embeddings[$j]), 6);
                }
            }
        }

        return $matrix;
    }

    /**
     * Find clusters of similar items based on embeddings
     * 
     * Groups items that have similarity above the threshold using
     * a simple greedy clustering algorithm.
     * 
     * @param array $items Array of items with 'id' and 'embedding' keys
     * @param float $threshold Minimum similarity for items to be in same cluster
     * @return array Array of clusters, each containing member items
     */
    public static function findSimilarityGroups(array $items, float $threshold = 0.85): array
    {
        $groups = [];
        $itemToGroup = [];

        for ($i = 0; $i < count($items); $i++) {
            for ($j = $i + 1; $j < count($items); $j++) {
                if (!isset($items[$i]['embedding']) || !isset($items[$j]['embedding'])) {
                    continue;
                }

                $similarity = self::cosineSimilarity(
                    $items[$i]['embedding'],
                    $items[$j]['embedding']
                );

                if ($similarity >= $threshold) {
                    $idA = $items[$i]['id'] ?? $i;
                    $idB = $items[$j]['id'] ?? $j;

                    if (isset($itemToGroup[$idA])) {
                        // Add B to A's group
                        $groupId = $itemToGroup[$idA];
                        if (!isset($itemToGroup[$idB])) {
                            $groups[$groupId]['members'][] = [
                                'id' => $idB,
                                'data' => $items[$j],
                                'similarity' => round($similarity, 4)
                            ];
                            $itemToGroup[$idB] = $groupId;
                        }
                    } elseif (isset($itemToGroup[$idB])) {
                        // Add A to B's group
                        $groupId = $itemToGroup[$idB];
                        $groups[$groupId]['members'][] = [
                            'id' => $idA,
                            'data' => $items[$i],
                            'similarity' => round($similarity, 4)
                        ];
                        $itemToGroup[$idA] = $groupId;
                    } else {
                        // Create new group
                        $groupId = count($groups);
                        $groups[$groupId] = [
                            'members' => [
                                [
                                    'id' => $idA,
                                    'data' => $items[$i],
                                    'similarity' => 1.0
                                ],
                                [
                                    'id' => $idB,
                                    'data' => $items[$j],
                                    'similarity' => round($similarity, 4)
                                ]
                            ]
                        ];
                        $itemToGroup[$idA] = $groupId;
                        $itemToGroup[$idB] = $groupId;
                    }
                }
            }
        }

        // Clean up the response
        foreach ($groups as &$group) {
            foreach ($group['members'] as &$member) {
                unset($member['data']['embedding']); // Remove embeddings from output
            }
        }

        return array_values($groups);
    }
} 
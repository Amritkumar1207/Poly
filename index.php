<?php
// Bot configuration
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: 'YOUR_BOT_TOKEN_HERE');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', 'user.json');
define('ERROR_LOG', 'error.log');

// Polymarket API Endpoints
define('GAMMA_API', 'https://gamma-api.polymarket.com');
define('DATA_API', 'https://data-api.polymarket.com');
define('CLOB_API', 'https://clob.polymarket.com');

// Initialize bot (set webhook)
function initializeBot() {
    $webhookUrl = getenv('WEBHOOK_URL') ?: 'https://your-render-url.onrender.com';
    $url = API_URL . 'setWebhook?url=' . urlencode($webhookUrl);
    
    try {
        $response = file_get_contents($url);
        $result = json_decode($response, true);
        if ($result['ok']) {
            logError("Webhook set successfully to: $webhookUrl");
            return true;
        } else {
            logError("Webhook setting failed: " . $response);
            return false;
        }
    } catch (Exception $e) {
        logError("Initialization failed: " . $e->getMessage());
        return false;
    }
}

// Error logging
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(ERROR_LOG, "[$timestamp] $message\n", FILE_APPEND);
}

// Data management
function loadUsers() {
    try {
        if (!file_exists(USERS_FILE)) {
            file_put_contents(USERS_FILE, json_encode([]));
        }
        return json_decode(file_get_contents(USERS_FILE), true) ?: [];
    } catch (Exception $e) {
        logError("Load users failed: " . $e->getMessage());
        return [];
    }
}

function saveUsers($users) {
    try {
        file_put_contents(USERS_FILE, json_encode($users, JSON_PRETTY_PRINT));
        return true;
    } catch (Exception $e) {
        logError("Save users failed: " . $e->getMessage());
        return false;
    }
}

// API Request Helper
function makeApiRequest($url, $method = 'GET', $data = null) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_USERAGENT, 'PolymarketBot/1.0');
    
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode === 200) {
        return json_decode($response, true);
    }
    
    return null;
}

// Get Polymarket Markets
function getPolymarketMarkets() {
    $url = GAMMA_API . '/markets?limit=5&active=true';
    return makeApiRequest($url);
}

// Get Market Data
function getMarketData($marketId) {
    $url = DATA_API . '/markets/' . $marketId;
    return makeApiRequest($url);
}

// Get Price Data
function getPriceData($marketId) {
    $url = CLOB_API . '/markets/' . $marketId . '/prices';
    return makeApiRequest($url);
}

// Message sending with inline keyboard
function sendMessage($chat_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'sendMessage?' . http_build_query($params);
        file_get_contents($url);
        return true;
    } catch (Exception $e) {
        logError("Send message failed: " . $e->getMessage());
        return false;
    }
}

// Edit message
function editMessage($chat_id, $message_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'editMessageText?' . http_build_query($params);
        file_get_contents($url);
        return true;
    } catch (Exception $e) {
        logError("Edit message failed: " . $e->getMessage());
        return false;
    }
}

// Main keyboard
function getMainKeyboard() {
    return [
        [['text' => '📊 Markets', 'callback_data' => 'markets'], ['text' => '💰 Portfolio', 'callback_data' => 'portfolio']],
        [['text' => '🔍 Search', 'callback_data' => 'search'], ['text' => '📈 Trending', 'callback_data' => 'trending']],
        [['text' => '❓ Help', 'callback_data' => 'help'], ['text' => '⚙️ Settings', 'callback_data' => 'settings']]
    ];
}

// Markets keyboard
function getMarketsKeyboard($markets) {
    $keyboard = [];
    foreach ($markets as $market) {
        $keyboard[] = [[
            'text' => substr($market['title'] ?? 'Market', 0, 50),
            'callback_data' => 'market_' . ($market['id'] ?? $market['marketId'] ?? '')
        ]];
    }
    $keyboard[] = [['text' => '🔙 Back', 'callback_data' => 'back_main']];
    return $keyboard;
}

// Process commands and callbacks
function processUpdate($update) {
    $users = loadUsers();
    
    // Handle messages
    if (isset($update['message'])) {
        $chat_id = $update['message']['chat']['id'];
        $text = trim($update['message']['text'] ?? '');
        $message_id = $update['message']['message_id'];
        
        // Create new user if doesn't exist
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'joined_date' => time(),
                'settings' => [
                    'notifications' => true,
                    'price_alerts' => []
                ],
                'portfolio' => [],
                'watchlist' => []
            ];
            saveUsers($users);
            
            sendMessage($chat_id, "Welcome to Polymarket Bot! 🤖\n\nI provide real-time market data, prices, and insights from Polymarket.\n\nUse the buttons below to explore markets!", getMainKeyboard());
        }
        
        // Handle /start command
        if ($text === '/start') {
            sendMessage($chat_id, "Welcome back! 🎯\n\nUse the buttons below to navigate:", getMainKeyboard());
        }
        
        // Handle text search
        elseif (!empty($text) && $text !== '/start') {
            searchMarkets($chat_id, $text);
        }
    }
    
    // Handle callback queries
    elseif (isset($update['callback_query'])) {
        $chat_id = $update['callback_query']['message']['chat']['id'];
        $message_id = $update['callback_query']['message']['message_id'];
        $data = $update['callback_query']['data'];
        
        switch (true) {
            case $data === 'markets':
                showMarkets($chat_id, $message_id);
                break;
                
            case $data === 'portfolio':
                showPortfolio($chat_id, $message_id, $users[$chat_id]);
                break;
                
            case $data === 'search':
                sendMessage($chat_id, "🔍 Send me a market name or keyword to search:", null);
                break;
                
            case $data === 'trending':
                showTrending($chat_id, $message_id);
                break;
                
            case $data === 'help':
                $help = "🤖 <b>Polymarket Bot Help</b>\n\n"
                    . "📊 <b>Markets:</b> View active prediction markets\n"
                    . "💰 <b>Portfolio:</b> Track your positions\n"
                    . "🔍 <b>Search:</b> Find specific markets\n"
                    . "📈 <b>Trending:</b> Most active markets\n"
                    . "⚙️ <b>Settings:</b> Configure notifications\n\n"
                    . "Data provided by Polymarket API\n"
                    . "Prices update in real-time!";
                editMessage($chat_id, $message_id, $help, getMainKeyboard());
                break;
                
            case $data === 'settings':
                showSettings($chat_id, $message_id, $users[$chat_id]);
                break;
                
            case $data === 'back_main':
                editMessage($chat_id, $message_id, "Main Menu:", getMainKeyboard());
                break;
                
            case strpos($data, 'market_') === 0:
                $marketId = substr($data, 7);
                showMarketDetails($chat_id, $message_id, $marketId);
                break;
                
            case strpos($data, 'watchlist_') === 0:
                $marketId = substr($data, 10);
                toggleWatchlist($chat_id, $marketId, $users);
                saveUsers($users);
                break;
        }
    }
}

// Show markets
function showMarkets($chat_id, $message_id) {
    $markets = getPolymarketMarkets();
    
    if ($markets && !empty($markets)) {
        $text = "📊 <b>Active Markets</b>\n\n";
        foreach (array_slice($markets, 0, 5) as $market) {
            $title = substr($market['title'] ?? 'Unknown', 0, 40);
            $volume = $market['volume24hr'] ?? 0;
            $text .= "🎯 <b>{$title}</b>\n";
            $text .= "💰 Volume: \${$volume}\n\n";
        }
        $text .= "Click a market below for details!";
        
        editMessage($chat_id, $message_id, $text, getMarketsKeyboard($markets));
    } else {
        editMessage($chat_id, $message_id, "❌ No markets available at the moment.", getMainKeyboard());
    }
}

// Show market details
function showMarketDetails($chat_id, $message_id, $marketId) {
    $marketData = getMarketData($marketId);
    $priceData = getPriceData($marketId);
    
    if ($marketData) {
        $title = $marketData['title'] ?? 'Market';
        $description = $marketData['description'] ?? 'No description';
        $volume = $marketData['volume24hr'] ?? 0;
        $price = $priceData['price'] ?? 'N/A';
        
        $text = "📊 <b>" . htmlspecialchars($title) . "</b>\n\n"
            . "📝 " . htmlspecialchars(substr($description, 0, 200)) . "...\n\n"
            . "💰 <b>Current Price:</b> {$price}%\n"
            . "📈 <b>24h Volume:</b> \${$volume}\n\n"
            . "Use buttons below to track this market!";
        
        $keyboard = [
            [['text' => '➕ Add to Watchlist', 'callback_data' => 'watchlist_' . $marketId]],
            [['text' => '🔙 Back to Markets', 'callback_data' => 'markets']]
        ];
        
        editMessage($chat_id, $message_id, $text, $keyboard);
    } else {
        editMessage($chat_id, $message_id, "❌ Market details not available.", getMarketsKeyboard([]));
    }
}

// Show trending markets
function showTrending($chat_id, $message_id) {
    $markets = getPolymarketMarkets();
    
    if ($markets) {
        usort($markets, function($a, $b) {
            return ($b['volume24hr'] ?? 0) - ($a['volume24hr'] ?? 0);
        });
        
        $text = "📈 <b>Trending Markets</b>\n\n";
        foreach (array_slice($markets, 0, 5) as $i => $market) {
            $title = substr($market['title'] ?? 'Unknown', 0, 35);
            $volume = $market['volume24hr'] ?? 0;
            $text .= "{$i}. 🎯 <b>{$title}</b>\n";
            $text .= "   💰 Volume: \${$volume}\n\n";
        }
        
        editMessage($chat_id, $message_id, $text, getMainKeyboard());
    } else {
        editMessage($chat_id, $message_id, "❌ No trending data available.", getMainKeyboard());
    }
}

// Search markets
function searchMarkets($chat_id, $query) {
    $markets = getPolymarketMarkets();
    $results = [];
    
    if ($markets) {
        foreach ($markets as $market) {
            if (stripos($market['title'] ?? '', $query) !== false) {
                $results[] = $market;
                if (count($results) >= 5) break;
            }
        }
    }
    
    if (!empty($results)) {
        $text = "🔍 <b>Search Results for: " . htmlspecialchars($query) . "</b>\n\n";
        foreach ($results as $market) {
            $title = substr($market['title'] ?? 'Unknown', 0, 40);
            $price = $market['price'] ?? 'N/A';
            $text .= "🎯 <b>{$title}</b>\n";
            $text .= "💰 Price: {$price}\n\n";
        }
        $text .= "Use Markets menu for full details!";
        sendMessage($chat_id, $text, getMainKeyboard());
    } else {
        sendMessage($chat_id, "❌ No markets found matching: " . htmlspecialchars($query), getMainKeyboard());
    }
}

// Show portfolio
function showPortfolio($chat_id, $message_id, $user) {
    if (empty($user['portfolio'])) {
        $text = "💰 <b>Your Portfolio</b>\n\nYou haven't added any positions yet.\n\nStart by exploring markets!";
        editMessage($chat_id, $message_id, $text, getMainKeyboard());
    } else {
        $text = "💰 <b>Your Portfolio</b>\n\n";
        foreach ($user['portfolio'] as $item) {
            $text .= "🎯 {$item['market']}\n";
            $text .= "📊 Position: {$item['position']}\n";
            $text .= "💰 Value: \${$item['value']}\n\n";
        }
        editMessage($chat_id, $message_id, $text, getMainKeyboard());
    }
}

// Show settings
function showSettings($chat_id, $message_id, $user) {
    $notifStatus = $user['settings']['notifications'] ? '✅ Enabled' : '❌ Disabled';
    
    $text = "⚙️ <b>Settings</b>\n\n"
        . "🔔 <b>Notifications:</b> {$notifStatus}\n"
        . "👁️ <b>Watchlist:</b> " . count($user['watchlist']) . " markets\n\n"
        . "Use buttons below to modify settings:";
    
    $keyboard = [
        [['text' => '🔔 Toggle Notifications', 'callback_data' => 'toggle_notifications']],
        [['text' => '🗑️ Clear Watchlist', 'callback_data' => 'clear_watchlist']],
        [['text' => '🔙 Back', 'callback_data' => 'back_main']]
    ];
    
    editMessage($chat_id, $message_id, $text, $keyboard);
}

// Toggle watchlist
function toggleWatchlist($chat_id, $marketId, &$users) {
    $user = &$users[$chat_id];
    
    $key = array_search($marketId, $user['watchlist']);
    if ($key !== false) {
        unset($user['watchlist'][$key]);
        $user['watchlist'] = array_values($user['watchlist']);
        sendMessage($chat_id, "✅ Removed from watchlist!");
    } else {
        $user['watchlist'][] = $marketId;
        sendMessage($chat_id, "✅ Added to watchlist!");
    }
}

// Webhook handler
function handleWebhook() {
    $input = file_get_contents('php://input');
    $update = json_decode($input, true);
    
    if ($update) {
        try {
            processUpdate($update);
        } catch (Exception $e) {
            logError("Processing error: " . $e->getMessage());
        }
    }
    
    // Return success response
    http_response_code(200);
    echo json_encode(['status' => 'ok']);
}

// Main execution
if (php_sapi_name() === 'cli') {
    // CLI mode - for testing
    echo "Polymarket Bot - Webhook Mode\n";
    echo "Set your webhook URL to: " . getenv('WEBHOOK_URL') . "\n";
    initializeBot();
} else {
    // Web mode - handle webhook
    handleWebhook();
}
?>
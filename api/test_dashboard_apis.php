<?php
header('Content-Type: text/html; charset=utf-8');
echo "<h1>🔍 Test des APIs Dashboard</h1>";
echo "<style>
    .success { color: green; font-weight: bold; }
    .error { color: red; font-weight: bold; }
    .warning { color: orange; font-weight: bold; }
    pre { background: #f5f5f5; padding: 10px; border-radius: 5px; overflow-x: auto; }
</style>";

// Test 1: Vérifier que les APIs existent
echo "<h2>1. Vérification des fichiers API</h2>";
$apiFiles = [
    'api/transactions.php' => 'Transactions API',
    'api/comptes.php' => 'Comptes API', 
    'api/settings.php' => 'Settings API',
    'api/categories.php' => 'Categories API',
    'api/tiers.php' => 'Tiers API'
];

foreach ($apiFiles as $file => $desc) {
    if (file_exists($file)) {
        echo "<span class='success'>✅ $desc : Fichier existe</span><br>";
    } else {
        echo "<span class='error'>❌ $desc : Fichier manquant ($file)</span><br>";
    }
}

// Test 2: Test direct des APIs
echo "<h2>2. Test des APIs Dashboard</h2>";

// Simuler les appels que fait le JavaScript
$tests = [
    'settings' => 'api/settings.php',
    'categories' => 'api/categories.php', 
    'comptes' => 'api/comptes.php',
    'clients' => 'api/tiers.php?type=client',
    'fournisseurs' => 'api/tiers.php?type=fournisseur',
    'stats' => 'api/transactions.php/stats',
    'transactions' => 'api/transactions.php?limit=10'
];

foreach ($tests as $name => $url) {
    echo "<h3>Test: $name</h3>";
    
    try {
        // Simuler l'appel HTTP interne
        $fullUrl = 'http://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['REQUEST_URI']) . '/' . $url;
        
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => 'Content-Type: application/json',
                'timeout' => 10
            ]
        ]);
        
        $result = @file_get_contents($fullUrl, false, $context);
        
        if ($result === false) {
            echo "<span class='error'>❌ Erreur d'appel vers $url</span><br>";
            continue;
        }
        
        $data = json_decode($result, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            echo "<span class='error'>❌ Réponse non-JSON pour $name</span><br>";
            echo "<pre>Réponse brute: " . htmlspecialchars(substr($result, 0, 500)) . "...</pre>";
        } else if (isset($data['error']) && $data['error']) {
            echo "<span class='error'>❌ Erreur API $name: " . $data['message'] . "</span><br>";
        } else {
            echo "<span class='success'>✅ API $name: OK</span><br>";
            if (isset($data['data'])) {
                if (is_array($data['data'])) {
                    echo "Nombre d'éléments: " . count($data['data']) . "<br>";
                } else {
                    echo "Type de données: " . gettype($data['data']) . "<br>";
                }
            }
        }
        
    } catch (Exception $e) {
        echo "<span class='error'>❌ Exception pour $name: " . $e->getMessage() . "</span><br>";
    }
}

// Test 3: Test direct de la base de données
echo "<h2>3. Test direct base de données</h2>";

try {
    require_once 'config/database.php';
    $db = Database::getInstance();
    
    // Test des tables essentielles
    $tables = ['settings', 'categories', 'comptes', 'tiers', 'transactions'];
    
    foreach ($tables as $table) {
        try {
            $result = $db->fetchOne("SELECT COUNT(*) as count FROM $table");
            echo "<span class='success'>✅ Table $table: " . $result['count'] . " enregistrements</span><br>";
        } catch (Exception $e) {
            echo "<span class='error'>❌ Table $table: " . $e->getMessage() . "</span><br>";
        }
    }
    
    // Test des données spécifiques au dashboard
    echo "<h3>Données Dashboard:</h3>";
    
    // Stats transactions
    try {
        $stats = $db->fetchOne("
            SELECT 
                COUNT(*) as total_transactions,
                COALESCE(SUM(CASE WHEN type = 'recette' THEN amount ELSE 0 END), 0) as total_recettes,
                COALESCE(SUM(CASE WHEN type = 'depense' THEN amount ELSE 0 END), 0) as total_depenses
            FROM transactions
        ");
        echo "<span class='success'>✅ Stats transactions:</span><br>";
        echo "- Total transactions: " . $stats['total_transactions'] . "<br>";
        echo "- Total recettes: " . $stats['total_recettes'] . "€<br>";
        echo "- Total dépenses: " . $stats['total_depenses'] . "€<br>";
    } catch (Exception $e) {
        echo "<span class='error'>❌ Erreur stats: " . $e->getMessage() . "</span><br>";
    }
    
    // Solde total comptes
    try {
        $solde = $db->fetchOne("SELECT COALESCE(SUM(balance), 0) as total_balance FROM comptes WHERE is_active = TRUE");
        echo "<span class='success'>✅ Solde total comptes: " . $solde['total_balance'] . "€</span><br>";
    } catch (Exception $e) {
        echo "<span class='error'>❌ Erreur solde: " . $e->getMessage() . "</span><br>";
    }
    
} catch (Exception $e) {
    echo "<span class='error'>❌ Erreur connexion BDD: " . $e->getMessage() . "</span><br>";
}

echo "<h2>4. Test JavaScript (ouvrez la console F12)</h2>";
echo "<button onclick='testJavaScriptAPIs()'>Tester les APIs JavaScript</button>";
echo "<div id='js-results'></div>";

?>
<script>
function testJavaScriptAPIs() {
    const resultsDiv = document.getElementById('js-results');
    resultsDiv.innerHTML = '<h3>Tests JavaScript en cours...</h3>';
    
    const tests = [
        { name: 'Settings', url: './api/settings.php' },
        { name: 'Categories', url: './api/categories.php' },
        { name: 'Comptes', url: './api/comptes.php' },
        { name: 'Stats', url: './api/transactions.php/stats' },
        { name: 'Transactions', url: './api/transactions.php?limit=5' }
    ];
    
    let results = [];
    
    tests.forEach(async (test, index) => {
        try {
            const response = await fetch(test.url);
            const data = await response.json();
            
            if (data.error) {
                results.push(`❌ ${test.name}: ${data.message}`);
            } else {
                results.push(`✅ ${test.name}: OK`);
            }
        } catch (error) {
            results.push(`❌ ${test.name}: ${error.message}`);
        }
        
        // Afficher les résultats au fur et à mesure
        resultsDiv.innerHTML = '<h3>Résultats JavaScript:</h3>' + 
            results.map(r => `<div style="color: ${r.startsWith('✅') ? 'green' : 'red'}">${r}</div>`).join('');
    });
}
</script>
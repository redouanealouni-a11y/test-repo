<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if (isset($_GET['action']) && $_GET['action'] === 'stats') {
    // Exemple basique
    $stmt = $pdo->query("
        SELECT 
            COALESCE(SUM(CASE WHEN type IN ('recette','virement_credit') THEN amount ELSE 0 END), 0) as total_recettes,
            COALESCE(SUM(CASE WHEN type IN ('depense','virement_debit') THEN amount ELSE 0 END), 0) as total_depenses,
            COUNT(*) as total_transactions
        FROM transactions
    ");
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'data' => $stats]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../config/database.php';

try {
    $db = Database::getInstance();
    $method = $_SERVER['REQUEST_METHOD'];

    // Déterminer le chemin demandé
    $path = $_SERVER['PATH_INFO'] ?? '';

    if (empty($path)) {
        $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
        $path = str_replace($scriptName, '', $uri);
    }

    // Permet aussi d'utiliser ?action=stats
    if (empty($path) && isset($_GET['action'])) {
        $path = '/' . $_GET['action'];
    }

    // Parse input data
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    // GET /api/transactions/stats - Récupérer les statistiques
   // GET /api/transactions/stats
if ($method === 'GET' && $path === '/stats') {
    try {
        // Calculer les stats avec gestion des erreurs
        $stats_query = "
            SELECT 
                COUNT(*) as total_transactions,
                COALESCE(SUM(CASE WHEN type = 'recette' THEN amount ELSE 0 END), 0) as total_recettes,
                COALESCE(SUM(CASE WHEN type = 'depense' THEN amount ELSE 0 END), 0) as total_depenses
            FROM transactions
        ";
        
        $stats = $db->fetchOne($stats_query);
        
        // Vérifier les valeurs et les limiter si nécessaire
        $total_transactions = max(0, intval($stats['total_transactions'] ?? 0));
        $total_recettes = max(0, floatval($stats['total_recettes'] ?? 0));
        $total_depenses = max(0, floatval($stats['total_depenses'] ?? 0));
        
        // Détecter les valeurs anormales (> 100 millions)
        if ($total_recettes > 100000000 || $total_depenses > 100000000) {
            error_log("ATTENTION: Valeurs de stats anormales détectées - Recettes: $total_recettes, Dépenses: $total_depenses");
            
            // En cas de valeurs anormales, recalculer en excluant les grosses transactions
            $stats_safe = $db->fetchOne("
                SELECT 
                    COUNT(*) as total_transactions,
                    COALESCE(SUM(CASE WHEN type = 'recette' AND amount <= 1000000 THEN amount ELSE 0 END), 0) as total_recettes,
                    COALESCE(SUM(CASE WHEN type = 'depense' AND amount <= 1000000 THEN amount ELSE 0 END), 0) as total_depenses
                FROM transactions
            ");
            
            $total_recettes = floatval($stats_safe['total_recettes']);
            $total_depenses = floatval($stats_safe['total_depenses']);
        }
        
        $result = [
            'total_transactions' => $total_transactions,
            'total_recettes' => $total_recettes,
            'total_depenses' => $total_depenses
        ];
        
        jsonResponse([
            'success' => true,
            'data' => $result
        ]);
        
    } catch (Exception $e) {
        error_log("Erreur stats: " . $e->getMessage());
        
        // En cas d'erreur, retourner des stats vides
        jsonResponse([
            'success' => true,
            'data' => [
                'total_transactions' => 0,
                'total_recettes' => 0,
                'total_depenses' => 0
            ]
        ]);
    }
}

    // GET /api/transactions - Récupérer toutes les transactions
    elseif ($method === 'GET' && empty($path)) {
        $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
        $search = $_GET['search'] ?? '';
        $type = $_GET['type'] ?? '';
        $account_id = $_GET['account_id'] ?? '';
        $month = $_GET['month'] ?? '';

        $where = ["1=1"];
        $params = [];

        if (!empty($search)) {
            $where[] = "t.description ILIKE ?";
            $params[] = '%' . $search . '%';
        }

        if (!empty($type)) {
            $where[] = "t.type = ?";
            $params[] = $type;
        }

        if (!empty($account_id)) {
            $where[] = "t.account_id = ?";
            $params[] = $account_id;
        }

        if (!empty($month)) {
            $where[] = "EXTRACT(MONTH FROM t.date) = ? AND EXTRACT(YEAR FROM t.date) = EXTRACT(YEAR FROM CURRENT_DATE)";
            $params[] = $month;
        }

        $sql = "
            SELECT 
                t.id,
                t.type,
                t.description,
                t.amount,
                t.date,
                t.balance_after,
                t.transfer_ref,
                t.notes,
                t.created_at,
                c.name as account_name,
                c.type as account_type,
                tiers.raison_sociale as tiers_name,
                cat.name as category_name
            FROM transactions t
            LEFT JOIN comptes c ON t.account_id = c.id
            LEFT JOIN tiers ON t.tiers_id = tiers.id
            LEFT JOIN categories cat ON t.category_id = cat.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY t.date DESC, t.created_at DESC
            LIMIT ?
        ";

        $params[] = $limit;
        $transactions = $db->fetchAll($sql, $params);

        jsonResponse([
            'success' => true,
            'data' => $transactions,
            'count' => count($transactions)
        ]);
    }

    // POST /api/transactions - Créer une nouvelle transaction
    elseif ($method === 'POST' && empty($path)) {
        $required = ['type', 'description', 'amount', 'account_id'];
        $errors = [];

        foreach ($required as $field) {
            if (!isset($input[$field]) || empty(trim($input[$field]))) {
                $errors[] = "Le champ '$field' est requis";
            }
        }

        if (!empty($errors)) {
            handleError(implode(', ', $errors), 400);
        }

        if (!is_numeric($input['amount']) || $input['amount'] <= 0) {
            handleError("Le montant doit être un nombre positif", 400);
        }

        $validTypes = ['recette', 'depense'];
        if (!in_array($input['type'], $validTypes)) {
            handleError("Type de transaction invalide", 400);
        }

        $db->getConnection()->beginTransaction();

        try {
            $compte = $db->fetchOne(
                "SELECT * FROM comptes WHERE id = ? AND is_active = TRUE",
                [$input['account_id']]
            );

            if (!$compte) {
                throw new Exception("Compte non trouvé");
            }

            $newBalance = $input['type'] === 'recette' 
                ? $compte['balance'] + $input['amount']
                : $compte['balance'] - $input['amount'];

            $sql = "
                INSERT INTO transactions (
                    id, type, description, amount, date, account_id, 
                    tiers_id, category_id, balance_after, notes
                ) VALUES (
                    uuid_generate_v4(), ?, ?, ?, ?, ?, ?, ?, ?, ?
                ) RETURNING id, created_at
            ";

            $params = [
                $input['type'],
                $input['description'],
                $input['amount'],
                $input['date'] ?? date('Y-m-d'),
                $input['account_id'],
                $input['tiers_id'] ?? null,
                $input['category_id'] ?? null,
                $newBalance,
                $input['notes'] ?? null
            ];

            $result = $db->fetchOne($sql, $params);

            $db->execute(
                "UPDATE comptes SET balance = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                [$newBalance, $input['account_id']]
            );

            $db->getConnection()->commit();

            $transaction = $db->fetchOne(
                "SELECT 
                    t.*,
                    c.name as account_name,
                    tiers.raison_sociale as tiers_name,
                    cat.name as category_name
                FROM transactions t
                LEFT JOIN comptes c ON t.account_id = c.id
                LEFT JOIN tiers ON t.tiers_id = tiers.id
                LEFT JOIN categories cat ON t.category_id = cat.id
                WHERE t.id = ?",
                [$result['id']]
            );

            jsonResponse([
                'success' => true,
                'message' => 'Transaction créée avec succès',
                'data' => $transaction
            ], 201);

        } catch (Exception $e) {
            $db->getConnection()->rollback();
            handleError($e->getMessage(), 500);
        }
    }

    // DELETE /api/transactions/{id} - Supprimer une transaction
    elseif ($method === 'DELETE' && !empty($path)) {
        $id = trim($path, '/');

        $transaction = $db->fetchOne(
            "SELECT * FROM transactions WHERE id = ?",
            [$id]
        );

        if (!$transaction) {
            handleError('Transaction non trouvée', 404);
        }

        $db->getConnection()->beginTransaction();

        try {
            $compte = $db->fetchOne("SELECT * FROM comptes WHERE id = ?", [$transaction['account_id']]);

            if ($transaction['type'] === 'recette') {
                $newBalance = $compte['balance'] - $transaction['amount'];
            } else {
                $newBalance = $compte['balance'] + $transaction['amount'];
            }

            $db->execute(
                "UPDATE comptes SET balance = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                [$newBalance, $transaction['account_id']]
            );

            $db->execute("DELETE FROM transactions WHERE id = ?", [$id]);

            $db->getConnection()->commit();

            jsonResponse([
                'success' => true,
                'message' => 'Transaction supprimée avec succès'
            ]);

        } catch (Exception $e) {
            $db->getConnection()->rollback();
            throw $e;
        }
    }

    else {
        handleError('Endpoint non trouvé', 404);
    }

} catch (Exception $e) {
    error_log("Erreur API transactions: " . $e->getMessage());
    handleError($e->getMessage(), 500);
}
?>

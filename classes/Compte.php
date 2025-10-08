<?php
require_once __DIR__ . '/../config/database.php';

/**
 * Classe Compte pour la gestion des comptes (caisses et banques)
 */
class Compte {
    private $db;
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * Créer un nouveau compte
     */
    public function create($data) {
        // Validation des données requises
        $required = ['name', 'type'];
        $errors = validateRequired($data, $required);
        
        if (!empty($errors)) {
            throw new Exception(implode(', ', $errors));
        }
        
        // Validation du type
        if (!in_array($data['type'], ['caisse', 'banque'])) {
            throw new Exception("Type de compte invalide. Doit être 'caisse' ou 'banque'");
        }
        
        // Validation du solde initial
        $balance = $data['balance'] ?? 0;
        if (!is_numeric($balance)) {
            throw new Exception("Le solde initial doit être un nombre");
        }
        
        try {
            $sql = "
                INSERT INTO comptes (id, name, type, balance, bank, description) 
                VALUES (uuid_generate_v4(), ?, ?, ?, ?, ?) 
                RETURNING *
            ";
            
            $params = [
                $data['name'],
                $data['type'],
                $balance,
                $data['bank'] ?? '',
                $data['description'] ?? ''
            ];
            
            return $this->db->fetchOne($sql, $params);
            
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'duplicate key') !== false) {
                throw new Exception("Un compte avec ce nom existe déjà");
            }
            throw $e;
        }
    }
    
    /**
     * Mettre à jour un compte
     */
    public function update($id, $data) {
        $compte = $this->getById($id);
        if (!$compte) {
            throw new Exception("Compte non trouvé");
        }
        
        $updates = [];
        $params = [];
        
        if (isset($data['name'])) {
            $updates[] = "name = ?";
            $params[] = $data['name'];
        }
        
        if (isset($data['bank'])) {
            $updates[] = "bank = ?";
            $params[] = $data['bank'];
        }
        
        if (isset($data['description'])) {
            $updates[] = "description = ?";
            $params[] = $data['description'];
        }
        
        if (isset($data['balance']) && is_numeric($data['balance'])) {
            $updates[] = "balance = ?";
            $params[] = $data['balance'];
        }
        
        if (empty($updates)) {
            throw new Exception("Aucune donnée à mettre à jour");
        }
        
        $updates[] = "updated_at = CURRENT_TIMESTAMP";
        $params[] = $id;
        
        $sql = "UPDATE comptes SET " . implode(', ', $updates) . " WHERE id = ? RETURNING *";
        
        return $this->db->fetchOne($sql, $params);
    }
    
    /**
     * Récupérer tous les comptes
     */
    public function getAll($type = null) {
        $sql = "SELECT * FROM comptes WHERE is_active = TRUE";
        $params = [];
        
        if ($type) {
            $sql .= " AND type = ?";
            $params[] = $type;
        }
        
        $sql .= " ORDER BY name ASC";
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * Récupérer un compte par ID
     */
    public function getById($id) {
        return $this->db->fetchOne(
            "SELECT * FROM comptes WHERE id = ? AND is_active = TRUE",
            [$id]
        );
    }
    
    /**
     * Supprimer un compte (soft delete)
     */
    public function delete($id) {
        $compte = $this->getById($id);
        if (!$compte) {
            throw new Exception("Compte non trouvé");
        }
        
        // Vérifier qu'il n'y a pas de transactions liées
        $transactions = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM transactions WHERE account_id = ?",
            [$id]
        );
        
        if ($transactions['count'] > 0) {
            throw new Exception("Impossible de supprimer un compte qui contient des transactions");
        }
        
        return $this->db->execute(
            "UPDATE comptes SET is_active = FALSE, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$id]
        );
    }
    
    /**
     * Récupérer l'historique des transactions d'un compte
     */
    public function getTransactionHistory($id, $limit = 50) {
        return $this->db->fetchAll(
            "SELECT * FROM v_transactions_details WHERE account_id = ? ORDER BY date DESC, created_at DESC LIMIT ?",
            [$id, $limit]
        );
    }
    
    /**
     * Récupérer les statistiques d'un compte
     */
    public function getStats($id) {
        $compte = $this->getById($id);
        if (!$compte) {
            throw new Exception("Compte non trouvé");
        }
        
        $stats = $this->db->fetchOne("
            SELECT 
                COUNT(*) as total_transactions,
                COALESCE(SUM(CASE WHEN type IN ('recette', 'virement_credit') THEN amount ELSE 0 END), 0) as total_entrees,
                COALESCE(SUM(CASE WHEN type IN ('depense', 'virement_debit') THEN amount ELSE 0 END), 0) as total_sorties
            FROM transactions 
            WHERE account_id = ?
        ", [$id]);
        
        return array_merge($compte, $stats);
    }
    
    /**
     * Récupérer le solde total par type de compte
     */
    public function getTotalBalanceByType() {
        return $this->db->fetchAll("
            SELECT 
                type,
                COUNT(*) as nb_comptes,
                COALESCE(SUM(balance), 0) as total_balance
            FROM comptes 
            WHERE is_active = TRUE 
            GROUP BY type
            ORDER BY type
        ");
    }
    
    /**
     * Rechercher des comptes
     */
    public function search($query, $type = null) {
        $sql = "SELECT * FROM comptes WHERE is_active = TRUE AND (name ILIKE ? OR description ILIKE ?)";
        $params = ['%' . $query . '%', '%' . $query . '%'];
        
        if ($type) {
            $sql .= " AND type = ?";
            $params[] = $type;
        }
        
        $sql .= " ORDER BY name ASC";
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * Vérifier si un compte peut être supprimé
     */
    public function canDelete($id) {
        $transactions = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM transactions WHERE account_id = ?",
            [$id]
        );
        
        return $transactions['count'] == 0;
    }
    
    /**
     * Récupérer les comptes avec leur nombre de transactions
     */
    public function getAllWithTransactionCount() {
        return $this->db->fetchAll("
            SELECT 
                c.*,
                COALESCE(t.transaction_count, 0) as transaction_count
            FROM comptes c
            LEFT JOIN (
                SELECT account_id, COUNT(*) as transaction_count
                FROM transactions 
                GROUP BY account_id
            ) t ON c.id = t.account_id
            WHERE c.is_active = TRUE
            ORDER BY c.name ASC
        ");
    }
}
?>
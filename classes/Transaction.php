<?php
require_once __DIR__ . '/../config/database.php';

/**
 * Classe Transaction pour la gestion des transactions
 */
class Transaction {
    private $db;
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * Créer une nouvelle transaction
     */
    public function create($data) {
        // Validation des données requises
        $required = ['type', 'description', 'amount', 'account_id'];
        $errors = validateRequired($data, $required);
        
        if (!empty($errors)) {
            throw new Exception(implode(', ', $errors));
        }
        
        // Validation du montant
        if (!is_numeric($data['amount']) || $data['amount'] <= 0) {
            throw new Exception("Le montant doit être un nombre positif");
        }
        
        // Validation du type
        $validTypes = ['recette', 'depense', 'virement_debit', 'virement_credit'];
        if (!in_array($data['type'], $validTypes)) {
            throw new Exception("Type de transaction invalide");
        }
        
        $this->db->beginTransaction();
        
        try {
            // Vérifier que le compte existe
            $compte = $this->db->fetchOne(
                "SELECT * FROM comptes WHERE id = ? AND is_active = TRUE",
                [$data['account_id']]
            );
            
            if (!$compte) {
                throw new Exception("Compte non trouvé");
            }
            
            // Calculer le nouveau solde
            $newBalance = $this->calculateNewBalance($compte, $data['type'], $data['amount']);
            
            // Insérer la transaction
            $transactionId = $this->insertTransaction($data, $newBalance);
            
            // Mettre à jour le solde du compte
            $this->updateAccountBalance($data['account_id'], $newBalance);
            
            $this->db->commit();
            
            return $this->getById($transactionId);
            
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }
    
    /**
     * Créer un virement entre comptes
     */
    public function createTransfer($fromAccountId, $toAccountId, $amount, $description = 'Virement de fonds') {
        if ($fromAccountId === $toAccountId) {
            throw new Exception("Impossible de faire un virement vers le même compte");
        }
        
        if (!is_numeric($amount) || $amount <= 0) {
            throw new Exception("Le montant doit être un nombre positif");
        }
        
        $this->db->beginTransaction();
        
        try {
            // Vérifier les comptes
            $fromAccount = $this->db->fetchOne(
                "SELECT * FROM comptes WHERE id = ? AND is_active = TRUE",
                [$fromAccountId]
            );
            
            $toAccount = $this->db->fetchOne(
                "SELECT * FROM comptes WHERE id = ? AND is_active = TRUE",
                [$toAccountId]
            );
            
            if (!$fromAccount || !$toAccount) {
                throw new Exception("Un ou plusieurs comptes introuvables");
            }
            
            // Vérifier le solde suffisant
            if ($fromAccount['balance'] < $amount) {
                throw new Exception("Solde insuffisant sur le compte source");
            }
            
            // Générer un ID de référence pour lier les deux transactions
            $transferRef = generateUUID();
            
            // Transaction de débit
            $debitData = [
                'type' => 'virement_debit',
                'description' => $description . ' (vers ' . $toAccount['name'] . ')',
                'amount' => $amount,
                'date' => date('Y-m-d'),
                'account_id' => $fromAccountId,
                'transfer_ref' => $transferRef
            ];
            
            // Transaction de crédit
            $creditData = [
                'type' => 'virement_credit',
                'description' => $description . ' (de ' . $fromAccount['name'] . ')',
                'amount' => $amount,
                'date' => date('Y-m-d'),
                'account_id' => $toAccountId,
                'transfer_ref' => $transferRef
            ];
            
            // Calculer les nouveaux soldes
            $newFromBalance = $fromAccount['balance'] - $amount;
            $newToBalance = $toAccount['balance'] + $amount;
            
            // Insérer les transactions
            $debitId = $this->insertTransaction($debitData, $newFromBalance);
            $creditId = $this->insertTransaction($creditData, $newToBalance);
            
            // Mettre à jour les soldes
            $this->updateAccountBalance($fromAccountId, $newFromBalance);
            $this->updateAccountBalance($toAccountId, $newToBalance);
            
            $this->db->commit();
            
            return [
                'debit' => $this->getById($debitId),
                'credit' => $this->getById($creditId),
                'transfer_ref' => $transferRef
            ];
            
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }
    
    /**
     * Récupérer toutes les transactions avec filtres
     */
    public function getAll($filters = []) {
        $where = ["1=1"];
        $params = [];
        
        if (!empty($filters['search'])) {
            $where[] = "t.description ILIKE ?";
            $params[] = '%' . $filters['search'] . '%';
        }
        
        if (!empty($filters['type'])) {
            $where[] = "t.type = ?";
            $params[] = $filters['type'];
        }
        
        if (!empty($filters['account_id'])) {
            $where[] = "t.account_id = ?";
            $params[] = $filters['account_id'];
        }
        
        if (!empty($filters['month'])) {
            $where[] = "EXTRACT(MONTH FROM t.date) = ? AND EXTRACT(YEAR FROM t.date) = EXTRACT(YEAR FROM CURRENT_DATE)";
            $params[] = $filters['month'];
        }
        
        if (!empty($filters['date_from'])) {
            $where[] = "t.date >= ?";
            $params[] = $filters['date_from'];
        }
        
        if (!empty($filters['date_to'])) {
            $where[] = "t.date <= ?";
            $params[] = $filters['date_to'];
        }
        
        $sql = "SELECT * FROM v_transactions_details t WHERE " . implode(' AND ', $where) . " ORDER BY t.date DESC, t.created_at DESC";
        
        if (!empty($filters['limit'])) {
            $sql .= " LIMIT " . intval($filters['limit']);
        }
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * Récupérer une transaction par ID
     */
    public function getById($id) {
        return $this->db->fetchOne(
            "SELECT * FROM v_transactions_details WHERE id = ?",
            [$id]
        );
    }
    
    /**
     * Supprimer une transaction
     */
    public function delete($id) {
        $transaction = $this->getById($id);
        if (!$transaction) {
            throw new Exception("Transaction non trouvée");
        }
        
        $this->db->beginTransaction();
        
        try {
            // Si c'est un virement, supprimer aussi la transaction liée
            if (!empty($transaction['transfer_ref'])) {
                // Récupérer les transactions liées
                $linkedTransactions = $this->db->fetchAll(
                    "SELECT * FROM transactions WHERE transfer_ref = ?",
                    [$transaction['transfer_ref']]
                );
                
                // Annuler les mouvements sur les comptes
                foreach ($linkedTransactions as $linkedTx) {
                    $compte = $this->db->fetchOne("SELECT * FROM comptes WHERE id = ?", [$linkedTx['account_id']]);
                    
                    if ($linkedTx['type'] === 'virement_debit') {
                        $newBalance = $compte['balance'] + $linkedTx['amount'];
                    } else {
                        $newBalance = $compte['balance'] - $linkedTx['amount'];
                    }
                    
                    $this->updateAccountBalance($linkedTx['account_id'], $newBalance);
                }
                
                // Supprimer toutes les transactions liées
                $this->db->execute(
                    "DELETE FROM transactions WHERE transfer_ref = ?",
                    [$transaction['transfer_ref']]
                );
                
            } else {
                // Transaction simple - annuler le mouvement
                $compte = $this->db->fetchOne("SELECT * FROM comptes WHERE id = ?", [$transaction['account_id']]);
                
                if ($transaction['type'] === 'recette') {
                    $newBalance = $compte['balance'] - $transaction['amount'];
                } else {
                    $newBalance = $compte['balance'] + $transaction['amount'];
                }
                
                $this->updateAccountBalance($transaction['account_id'], $newBalance);
                
                // Supprimer la transaction
                $this->db->execute("DELETE FROM transactions WHERE id = ?", [$id]);
            }
            
            $this->db->commit();
            return true;
            
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }
    
    /**
     * Obtenir les statistiques
     */
    public function getStats($filters = []) {
        $where = ["1=1"];
        $params = [];
        
        if (!empty($filters['date_from'])) {
            $where[] = "date >= ?";
            $params[] = $filters['date_from'];
        }
        
        if (!empty($filters['date_to'])) {
            $where[] = "date <= ?";
            $params[] = $filters['date_to'];
        }
        
        $sql = "
            SELECT 
                COALESCE(SUM(CASE WHEN type = 'recette' THEN amount ELSE 0 END), 0) as total_recettes,
                COALESCE(SUM(CASE WHEN type = 'depense' THEN amount ELSE 0 END), 0) as total_depenses,
                COUNT(*) as total_transactions
            FROM transactions 
            WHERE " . implode(' AND ', $where);
        
        return $this->db->fetchOne($sql, $params);
    }
    
    // Méthodes privées
    private function calculateNewBalance($compte, $type, $amount) {
        switch ($type) {
            case 'recette':
            case 'virement_credit':
                return $compte['balance'] + $amount;
            case 'depense':
            case 'virement_debit':
                return $compte['balance'] - $amount;
            default:
                throw new Exception("Type de transaction invalide");
        }
    }
    
    private function insertTransaction($data, $balanceAfter) {
        $sql = "
            INSERT INTO transactions (
                id, type, description, amount, date, account_id, 
                tiers_id, category_id, balance_after, transfer_ref, notes
            ) VALUES (
                uuid_generate_v4(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
            ) RETURNING id
        ";
        
        $params = [
            $data['type'],
            $data['description'],
            $data['amount'],
            $data['date'] ?? date('Y-m-d'),
            $data['account_id'],
            $data['tiers_id'] ?? null,
            $data['category_id'] ?? null,
            $balanceAfter,
            $data['transfer_ref'] ?? null,
            $data['notes'] ?? null
        ];
        
        $result = $this->db->fetchOne($sql, $params);
        return $result['id'];
    }
    
    private function updateAccountBalance($accountId, $newBalance) {
        $this->db->execute(
            "UPDATE comptes SET balance = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$newBalance, $accountId]
        );
    }
}
?>
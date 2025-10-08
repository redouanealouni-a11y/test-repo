<?php
require_once __DIR__ . '/../config/database.php';

/**
 * Classe Tiers pour la gestion des clients et fournisseurs
 */
class Tiers {
    private $db;
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * Créer un nouveau tiers
     */
    public function create($data) {
        // Validation des données requises
        $required = ['type', 'raison_sociale'];
        $errors = validateRequired($data, $required);
        
        if (!empty($errors)) {
            throw new Exception(implode(', ', $errors));
        }
        
        // Validation du type
        if (!in_array($data['type'], ['client', 'fournisseur'])) {
            throw new Exception("Type de tiers invalide. Doit être 'client' ou 'fournisseur'");
        }
        
        // Validation de l'email si fourni
        if (!empty($data['email'])) {
            $emailError = validateEmail($data['email']);
            if ($emailError) {
                throw new Exception($emailError);
            }
        }
        
        // Génération automatique du code si non fourni
        if (empty($data['code'])) {
            $data['code'] = $this->generateCode($data['type'], $data['raison_sociale']);
        }
        
        try {
            $sql = "
                INSERT INTO tiers (
                    id, code, type, raison_sociale, contact, telephone, 
                    email, siret, adresse, notes, solde
                ) VALUES (
                    uuid_generate_v4(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                ) RETURNING *
            ";
            
            $params = [
                $data['code'],
                $data['type'],
                $data['raison_sociale'],
                $data['contact'] ?? '',
                $data['telephone'] ?? '',
                $data['email'] ?? '',
                $data['siret'] ?? '',
                $data['adresse'] ?? '',
                $data['notes'] ?? '',
                $data['solde'] ?? 0
            ];
            
            return $this->db->fetchOne($sql, $params);
            
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'duplicate key') !== false) {
                if (strpos($e->getMessage(), 'code') !== false) {
                    throw new Exception("Un tiers avec ce code existe déjà");
                }
                throw new Exception("Un tiers avec ces informations existe déjà");
            }
            throw $e;
        }
    }
    
    /**
     * Mettre à jour un tiers
     */
    public function update($id, $data) {
        $tiers = $this->getById($id);
        if (!$tiers) {
            throw new Exception("Tiers non trouvé");
        }
        
        // Validation de l'email si fourni
        if (!empty($data['email'])) {
            $emailError = validateEmail($data['email']);
            if ($emailError) {
                throw new Exception($emailError);
            }
        }
        
        $updates = [];
        $params = [];
        
        $fields = ['code', 'raison_sociale', 'contact', 'telephone', 'email', 'siret', 'adresse', 'notes'];
        
        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $updates[] = "$field = ?";
                $params[] = $data[$field];
            }
        }
        
        if (isset($data['solde']) && is_numeric($data['solde'])) {
            $updates[] = "solde = ?";
            $params[] = $data['solde'];
        }
        
        if (empty($updates)) {
            throw new Exception("Aucune donnée à mettre à jour");
        }
        
        $updates[] = "updated_at = CURRENT_TIMESTAMP";
        $params[] = $id;
        
        try {
            $sql = "UPDATE tiers SET " . implode(', ', $updates) . " WHERE id = ? RETURNING *";
            return $this->db->fetchOne($sql, $params);
            
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'duplicate key') !== false) {
                throw new Exception("Un tiers avec ce code existe déjà");
            }
            throw $e;
        }
    }
    
    /**
     * Récupérer tous les tiers
     */
    public function getAll($type = null) {
        $sql = "SELECT * FROM tiers WHERE is_active = TRUE";
        $params = [];
        
        if ($type) {
            $sql .= " AND type = ?";
            $params[] = $type;
        }
        
        $sql .= " ORDER BY raison_sociale ASC";
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * Récupérer un tiers par ID
     */
    public function getById($id) {
        return $this->db->fetchOne(
            "SELECT * FROM tiers WHERE id = ? AND is_active = TRUE",
            [$id]
        );
    }
    
    /**
     * Récupérer un tiers par code
     */
    public function getByCode($code) {
        return $this->db->fetchOne(
            "SELECT * FROM tiers WHERE code = ? AND is_active = TRUE",
            [$code]
        );
    }
    
    /**
     * Supprimer un tiers (soft delete)
     */
    public function delete($id) {
        $tiers = $this->getById($id);
        if (!$tiers) {
            throw new Exception("Tiers non trouvé");
        }
        
        // Vérifier qu'il n'y a pas de transactions liées
        $transactions = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM transactions WHERE tiers_id = ?",
            [$id]
        );
        
        if ($transactions['count'] > 0) {
            throw new Exception("Impossible de supprimer un tiers qui a des transactions associées");
        }
        
        return $this->db->execute(
            "UPDATE tiers SET is_active = FALSE, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$id]
        );
    }
    
    /**
     * Rechercher des tiers
     */
    public function search($query, $type = null) {
        $sql = "
            SELECT * FROM tiers 
            WHERE is_active = TRUE 
            AND (
                raison_sociale ILIKE ? OR 
                code ILIKE ? OR 
                contact ILIKE ? OR 
                email ILIKE ? OR 
                telephone ILIKE ?
            )
        ";
        
        $searchTerm = '%' . $query . '%';
        $params = [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm];
        
        if ($type) {
            $sql .= " AND type = ?";
            $params[] = $type;
        }
        
        $sql .= " ORDER BY raison_sociale ASC";
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * Récupérer l'historique des transactions d'un tiers
     */
    public function getTransactionHistory($id, $limit = 50) {
        return $this->db->fetchAll(
            "SELECT * FROM v_transactions_details WHERE tiers_id = ? ORDER BY date DESC, created_at DESC LIMIT ?",
            [$id, $limit]
        );
    }
    
    /**
     * Mettre à jour le solde d'un tiers
     */
    public function updateSolde($id, $amount, $operation = 'add') {
        $tiers = $this->getById($id);
        if (!$tiers) {
            throw new Exception("Tiers non trouvé");
        }
        
        if (!is_numeric($amount)) {
            throw new Exception("Le montant doit être numérique");
        }
        
        $newSolde = $operation === 'add' 
            ? $tiers['solde'] + $amount 
            : $tiers['solde'] - $amount;
        
        return $this->db->execute(
            "UPDATE tiers SET solde = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$newSolde, $id]
        );
    }
    
    /**
     * Récupérer les statistiques d'un tiers
     */
    public function getStats($id) {
        $tiers = $this->getById($id);
        if (!$tiers) {
            throw new Exception("Tiers non trouvé");
        }
        
        $stats = $this->db->fetchOne("
            SELECT 
                COUNT(*) as total_transactions,
                COALESCE(SUM(CASE WHEN type = 'recette' THEN amount ELSE 0 END), 0) as total_recettes,
                COALESCE(SUM(CASE WHEN type = 'depense' THEN amount ELSE 0 END), 0) as total_depenses,
                MAX(date) as derniere_transaction
            FROM transactions 
            WHERE tiers_id = ?
        ", [$id]);
        
        return array_merge($tiers, $stats);
    }
    
    /**
     * Récupérer les tiers avec leur nombre de transactions
     */
    public function getAllWithTransactionCount($type = null) {
        $sql = "
            SELECT 
                t.*,
                COALESCE(tr.transaction_count, 0) as transaction_count,
                tr.derniere_transaction
            FROM tiers t
            LEFT JOIN (
                SELECT 
                    tiers_id, 
                    COUNT(*) as transaction_count,
                    MAX(date) as derniere_transaction
                FROM transactions 
                WHERE tiers_id IS NOT NULL
                GROUP BY tiers_id
            ) tr ON t.id = tr.tiers_id
            WHERE t.is_active = TRUE
        ";
        
        $params = [];
        
        if ($type) {
            $sql .= " AND t.type = ?";
            $params[] = $type;
        }
        
        $sql .= " ORDER BY t.raison_sociale ASC";
        
        return $this->db->fetchAll($sql, $params);
    }
    
    /**
     * Vérifier si un tiers peut être supprimé
     */
    public function canDelete($id) {
        $transactions = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM transactions WHERE tiers_id = ?",
            [$id]
        );
        
        return $transactions['count'] == 0;
    }
    
    /**
     * Générer un code automatique pour un tiers
     */
    private function generateCode($type, $raisonSociale) {
        $prefix = $type === 'client' ? 'CLI' : 'FOU';
        
        // Prendre les 3 premières lettres de la raison sociale
        $raisonPart = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $raisonSociale), 0, 3));
        
        // Trouver le prochain numéro disponible
        $existingCodes = $this->db->fetchAll(
            "SELECT code FROM tiers WHERE code LIKE ? ORDER BY code DESC",
            [$prefix . $raisonPart . '%']
        );
        
        $nextNumber = 1;
        if (!empty($existingCodes)) {
            foreach ($existingCodes as $existing) {
                $number = intval(substr($existing['code'], -3));
                if ($number >= $nextNumber) {
                    $nextNumber = $number + 1;
                }
            }
        }
        
        return $prefix . $raisonPart . sprintf('%03d', $nextNumber);
    }
}
?>
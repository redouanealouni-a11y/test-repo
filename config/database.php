<?php
/**
 * Configuration de la base de données PostgreSQL
 * Application de Gestion de Caisse
 */

// Charger la configuration locale si elle existe
if (file_exists(__DIR__ . '/config_local.php')) {
    require_once __DIR__ . '/config_local.php';
}

// Configuration de la base de données (valeurs par défaut si config_local.php n'existe pas)
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_PORT')) define('DB_PORT', '5432');
if (!defined('DB_NAME')) define('DB_NAME', 'caisse_regie');
if (!defined('DB_USER')) define('DB_USER', 'postgres');
if (!defined('DB_PASS')) define('DB_PASS', 'admin');

// Configuration de l'application
define('APP_NAME', 'Gestion de Caisse Régie');
define('APP_VERSION', '2.0.0');
define('APP_DEBUG', true);

// Timezone
date_default_timezone_set('Europe/Paris');

// Charset pour PostgreSQL
define('DB_CHARSET', 'utf8');

// Configuration des sessions
ini_set('session.cookie_lifetime', 86400); // 24 heures
session_start();

// Configuration des erreurs
if (APP_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

/**
 * Classe de connexion à la base de données
 */
class Database {
    private static $instance = null;
    private $connection;
    
    private function __construct() {
        try {
            $dsn = sprintf(
                "pgsql:host=%s;port=%s;dbname=%s",
                DB_HOST,
                DB_PORT,
                DB_NAME
            );
            
            $this->connection = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            
            // Définir le schema de recherche
            $this->connection->exec("SET search_path TO public");
            
        } catch (PDOException $e) {
            die("Erreur de connexion à la base de données : " . $e->getMessage());
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    public function query($sql, $params = []) {
        try {
            $stmt = $this->connection->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            if (APP_DEBUG) {
                throw new Exception("Erreur SQL : " . $e->getMessage() . " | Query: " . $sql);
            } else {
                throw new Exception("Erreur de base de données");
            }
        }
    }
    
    public function fetchAll($sql, $params = []) {
        return $this->query($sql, $params)->fetchAll();
    }
    
    public function fetchOne($sql, $params = []) {
        return $this->query($sql, $params)->fetch();
    }
    
    public function execute($sql, $params = []) {
        return $this->query($sql, $params)->rowCount();
    }
    
    public function lastInsertId($sequence = null) {
        return $this->connection->lastInsertId($sequence);
    }
    
    public function beginTransaction() {
        return $this->connection->beginTransaction();
    }
    
    public function commit() {
        return $this->connection->commit();
    }
    
    public function rollback() {
        return $this->connection->rollback();
    }
}

/**
 * Fonctions utilitaires globales
 */
function formatCurrency($amount, $currency = null) {
    // Si pas de devise spécifiée, utiliser EUR par défaut
    if ($currency === null) {
        $currency = 'EUR';
    }

    // Symboles des devises
    $symbols = [
        'EUR' => '€',
        'USD' => '$', 
        'GBP' => '£',
        'DZD' => 'DA'
    ];

    $symbol = $symbols[$currency] ?? '€';

    // Sécuriser le montant
    $amount = is_numeric($amount) ? floatval($amount) : 0;

    // Format à la française : 1 234,56 €
    return number_format($amount, 2, ',', ' ') . ' ' . $symbol;
}


function formatDate($date) {
    if (is_string($date)) {
        $date = new DateTime($date);
    }
    return $date->format('d/m/Y');
}

function formatDateTime($datetime) {
    if (is_string($datetime)) {
        $datetime = new DateTime($datetime);
    }
    return $datetime->format('d/m/Y H:i');
}

function generateUUID() {
    return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
}

/**
 * Fonction de réponse JSON
 */
function jsonResponse($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Fonction de gestion des erreurs
 */
function handleError($message, $status = 500) {
    jsonResponse([
        'error' => true,
        'message' => $message,
        'status' => $status
    ], $status);
}

/**
 * Validation des données
 */
function validateRequired($data, $required_fields) {
    $errors = [];
    foreach ($required_fields as $field) {
        if (!isset($data[$field]) || empty(trim($data[$field]))) {
            $errors[] = "Le champ '$field' est requis";
        }
    }
    return $errors;
}

function validateNumber($value, $field_name = 'valeur') {
    if (!is_numeric($value)) {
        return "Le champ '$field_name' doit être un nombre";
    }
    return null;
}

function validateEmail($email) {
    if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return "L'adresse email n'est pas valide";
    }
    return null;
}
?>
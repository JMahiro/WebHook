<?php
require __DIR__ . '/vendor/autoload.php';

// Carregar variáveis de ambiente (se estiver usando dotenv, senão o getenv() pega direto do ambiente)
$mercadoPagoAccessToken = getenv('mercadoPagoAccessToken');
$dbHost = getenv('DB_HOST');
$dbName = getenv('DB_NAME');
$dbUser  = getenv('DB_USER');
$dbPass = getenv('DB_PASS');

// Configurar conexão PDO com banco de dados
try {
    $dsn = "mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser , $dbPass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    http_response_code(500);
    echo "Erro ao conectar ao banco de dados: " . $e->getMessage();
    exit;
}

use MercadoPago\MercadoPagoConfig;
use MercadoPago\Client\Payment\PaymentClient;

// Configurar token do Mercado Pago a partir da variável de ambiente
MercadoPagoConfig::setAccessToken($mercadoPagoAccessToken);

// Captura corpo da notificação
$input = json_decode(file_get_contents("php://input"), true);

// Verifica se o evento é do tipo esperado (exemplo: payment.updated)
$action = $input['action'] ?? '';
if ($action !== 'payment.updated') {
    http_response_code(200);
    echo "Evento ignorado";
    exit;
}

if (!isset($input['data']['id'])) {
    http_response_code(400);
    echo "No payment ID";
    exit;
}

$paymentId = $input['data']['id'];

// Buscar status real no Mercado Pago
$client = new PaymentClient();
$payment = $client->get($paymentId);

$status = $payment->status; // "pending", "approved", "cancelled", etc.
$date   = date("Y-m-d H:i:s");

// Mapear status Mercado Pago para nosso banco (inteiros)
if ($status === "approved") {
    $newStatus = 2;  // pago/completado
    $paid = 2;
    $atPayment = $date;
} elseif (in_array($status, ["cancelled", "rejected", "expired"])) {
    $newStatus = 1;  // cancelado
    $paid = 1;
    $atPayment = null;
} else {
    $newStatus = 0;  // pendente ou outro
    $paid = 0;
    $atPayment = null;
}

// Verifica se o QR code está disponível para evitar erro
$qrCode = $payment->point_of_interaction->transaction_data->qr_code ?? null;
if (!$qrCode) {
    http_response_code(400);
    echo "QR code não encontrado";
    exit;
}

// Atualizar banco
$stmt = $pdo->prepare("UPDATE payments 
                       SET status = ?, paid = ?, at_payment_update = ? 
                       WHERE pix_code = ?");
$stmt->execute([$newStatus, $paid, $atPayment, $qrCode]);

http_response_code(200);
echo "OK";
?>

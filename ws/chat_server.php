<?php
// ws/chat_server.php
// Ratchet WebSocket server. Deploy to Render/Railway/Fly. Requires vendor/autoload.php and db_connect.php adjusted to use env vars.
require __DIR__ . '/../vendor/autoload.php';

// We will build a simple mysqli connection using env vars so this file is standalone
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: 'fpf_database';
$dbPort = getenv('DB_PORT') ?: 3306;

$mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
if ($mysqli->connect_errno) {
    echo "DB connection failed: " . $mysqli->connect_error . PHP_EOL;
    exit(1);
}

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;

class ProjectChatServer implements MessageComponentInterface {
    protected $clients;
    protected $db;

    public function __construct($db) {
        $this->clients = new \SplObjectStorage;
        $this->db = $db;
        echo "ProjectChatServer initialized\n";
    }

    public function onOpen(ConnectionInterface $conn) {
        // parse query params
        $query = $conn->httpRequest->getUri()->getQuery();
        parse_str($query, $params);
        $conn->user_id = isset($params['user_id']) ? intval($params['user_id']) : 0;
        $conn->project_id = isset($params['project_id']) ? intval($params['project_id']) : 0;

        // Validate membership
        if (!$conn->user_id || !$conn->project_id) {
            $conn->send(json_encode(['type'=>'error','message'=>'user_id & project_id required']));
            $conn->close();
            return;
        }

        // Check DB: user must be employer or freelancer on project
        $stmt = $this->db->prepare("SELECT employer_id, freelancer_id FROM projects WHERE id = ?");
        $stmt->bind_param('i', $conn->project_id);
        $stmt->execute();
        $res = $stmt->get_result();
        $proj = $res->fetch_assoc();
        $stmt->close();
        if (!$proj || (intval($proj['employer_id']) !== $conn->user_id && intval($proj['freelancer_id']) !== $conn->user_id)) {
            $conn->send(json_encode(['type'=>'error','message'=>'Access denied']));
            $conn->close();
            return;
        }

        $this->clients->attach($conn);
        echo "Connected: user {$conn->user_id} project {$conn->project_id}\n";
    }

    public function onMessage(ConnectionInterface $from, $msg) {
        $data = json_decode($msg, true);
        if (!$data || empty($data['message'])) {
            return;
        }

        $project_id = intval($from->project_id);
        $sender_id  = intval($from->user_id);
        $message    = trim($data['message']);

        // Insert into DB
        $stmt = $this->db->prepare("INSERT INTO project_messages (project_id, sender_id, message, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param('iis', $project_id, $sender_id, $message);
        $stmt->execute();
        $insert_id = $stmt->insert_id;
        $stmt->close();

        // Build payload
        $payload = [
            'type' => 'message',
            'id' => $insert_id,
            'project_id' => $project_id,
            'sender_id' => $sender_id,
            'message' => $message,
            'created_at' => date('Y-m-d H:i:s')
        ];

        $payload_json = json_encode($payload);

        // Broadcast to clients on same project
        foreach ($this->clients as $client) {
            if (isset($client->project_id) && intval($client->project_id) === $project_id) {
                $client->send($payload_json);
            }
        }

        echo "Project {$project_id} message from {$sender_id}\n";
    }

    public function onClose(ConnectionInterface $conn) {
        $this->clients->detach($conn);
        echo "Connection closed: user {$conn->user_id} project {$conn->project_id}\n";
    }

    public function onError(ConnectionInterface $conn, \Exception $e) {
        echo "Error: {$e->getMessage()}\n";
        $conn->close();
    }
}

// Listen on $PORT (Render sets $PORT)
$port = getenv('PORT') ? intval(getenv('PORT')) : 8080;

$server = Ratchet\Server\IoServer::factory(
    new Ratchet\Http\HttpServer(
        new Ratchet\WebSocket\WsServer(
            new ProjectChatServer($mysqli)
        )
    ),
    $port
);

echo "Starting Ratchet on port {$port}\n";
$server->run();

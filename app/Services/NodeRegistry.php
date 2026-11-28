<?php

namespace App\Services;

use Workerman\Connection\TcpConnection;

/**
 * In-memory registry for active WebSocket node connections.
 * Runs inside the Workerman process.
 */
class NodeRegistry
{
    /**
     * @var array<int, array<int, TcpConnection>> nodeId → [connId => connection]
     *
     * A single node_id can legitimately be served by several physical servers
     * (e.g. node 150 runs on 4 machines for in-China multi-line coverage).
     * Keep every connection and broadcast events to all of them instead of
     * closing the older one — closing caused endless ws reconnect ping-pong.
     */
    private static array $connections = [];

    /** @var array<int, TcpConnection> machineId → connection */
    private static array $machineConnections = [];

    public static function add(int $nodeId, TcpConnection $conn): void
    {
        self::$connections[$nodeId][$conn->id] = $conn;
    }

    public static function addMachine(int $machineId, TcpConnection $conn): void
    {
        if (isset(self::$machineConnections[$machineId]) && self::$machineConnections[$machineId] !== $conn) {
            self::$machineConnections[$machineId]->close();
        }
        self::$machineConnections[$machineId] = $conn;
    }

    /**
     * Remove one node connection. With a specific connection only that entry is
     * dropped (other servers serving the same node keep working); null removes
     * the whole node mapping.
     */
    public static function remove(int $nodeId, ?TcpConnection $conn = null): void
    {
        if ($conn !== null) {
            unset(self::$connections[$nodeId][$conn->id]);
            if (empty(self::$connections[$nodeId])) {
                unset(self::$connections[$nodeId]);
            }
            return;
        }
        unset(self::$connections[$nodeId]);
    }

    public static function removeMachine(int $machineId, ?TcpConnection $conn = null): void
    {
        if ($conn !== null && isset(self::$machineConnections[$machineId]) && self::$machineConnections[$machineId] !== $conn) {
            return;
        }
        unset(self::$machineConnections[$machineId]);
    }

    public static function get(int $nodeId): ?TcpConnection
    {
        if (empty(self::$connections[$nodeId])) {
            return null;
        }
        return reset(self::$connections[$nodeId]);
    }

    /**
     * Every live connection serving a node_id (several servers can share one).
     *
     * @return array<int, TcpConnection>
     */
    public static function getAll(int $nodeId): array
    {
        return self::$connections[$nodeId] ?? [];
    }

    public static function getMachine(int $machineId): ?TcpConnection
    {
        return self::$machineConnections[$machineId] ?? null;
    }

    /**
     * Send a JSON message to a specific node, fanning out to every server that
     * registered the same node_id.
     */
    public static function send(int $nodeId, string $event, array $data): bool
    {
        $conns = self::$connections[$nodeId] ?? [];
        if (empty($conns)) {
            return false;
        }

        $sent = false;
        foreach ($conns as $conn) {
            if ($conn->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
                continue;
            }

            // Machine-mode connections multiplex multiple node IDs through the same
            // socket, so node-scoped events must carry node_id for the client mux.
            // Use machineId (set at auth, stable) rather than machineNodeIds: the
            // latter can be empty/stale right after a reconnect, which silently
            // dropped the node_id and made the client discard the event.
            $payloadData = $data;
            if (!empty($conn->machineId) && $event !== 'sync.nodes' && !array_key_exists('node_id', $payloadData)) {
                $payloadData['node_id'] = $nodeId;
            }

            $conn->send(json_encode([
                'event' => $event,
                'data' => $payloadData,
                'timestamp' => time(),
            ]));
            $sent = true;
        }

        return $sent;
    }

    /**
     * Update in-memory registry when a machine's node set changes.
     * Called from the WS process when a sync.nodes event is dispatched.
     */
    public static function refreshMachineNodes(int $machineId, array $newNodeIds): void
    {
        $conn = self::getMachine($machineId);
        if (!$conn) {
            return;
        }

        $oldNodeIds = $conn->machineNodeIds ?? [];

        // Remove nodes no longer on this machine
        foreach (array_diff($oldNodeIds, $newNodeIds) as $removedId) {
            self::remove($removedId, $conn);
        }

        // Add newly assigned nodes (via add() to close any stale standalone connection)
        foreach ($newNodeIds as $nodeId) {
            self::add($nodeId, $conn);
        }

        $conn->machineNodeIds = $newNodeIds;
    }

    public static function sendMachine(int $machineId, string $event, array $data): bool
    {
        $conn = self::getMachine($machineId);
        if (!$conn) {
            return false;
        }

        $payload = json_encode([
            'event' => $event,
            'data' => $data,
            'timestamp' => time(),
        ]);

        $conn->send($payload);
        return true;
    }

    /**
     * A node is online if at least one server serving that node_id is connected.
     */
    public static function isOnline(int $nodeId): bool
    {
        foreach (self::$connections[$nodeId] ?? [] as $conn) {
            if ($conn->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get all connected node IDs.
     * @return int[]
     */
    public static function getConnectedNodeIds(): array
    {
        return array_keys(self::$connections);
    }

    public static function count(): int
    {
        return count(self::$connections);
    }

    /**
     * @return int[]
     */
    public static function getConnectedMachineIds(): array
    {
        return array_keys(self::$machineConnections);
    }

    public static function machineCount(): int
    {
        return count(self::$machineConnections);
    }
}


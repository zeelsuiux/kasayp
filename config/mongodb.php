<?php
/**
 * MongoDB Atlas Enterprise Connection & Query Engine
 * Diamond ERP
 */

declare(strict_types=1);

define('MONGO_URI', getenv('MONGO_URI') ?: 'mongodb+srv://zeelskasyap_db_user:zeelskasyap_db_user@cluster0.sslk2zp.mongodb.net/?retryWrites=true&w=majority');
define('MONGO_DB_NAME', getenv('MONGO_DB_NAME') ?: 'diamond_erp');

function getMongoManager(): MongoDB\Driver\Manager {
    static $manager = null;
    if ($manager === null) {
        if (!class_exists('MongoDB\Driver\Manager')) {
            throw new \RuntimeException("PHP MongoDB Extension is not enabled on this server. Please enable 'mongodb' in Hostinger PHP Extensions.");
        }
        $options = [
            'serverSelectionTimeoutMS' => 5000,
            'connectTimeoutMS' => 5000,
            'retryWrites' => true,
            'w' => 'majority',
        ];
        $manager = new MongoDB\Driver\Manager(MONGO_URI, $options);
    }
    return $manager;
}

function mongo_namespace(string $collection): string {
    return MONGO_DB_NAME . '.' . $collection;
}

/**
 * Find documents matching filter
 */
function mongo_find(string $collection, array $filter = [], array $options = []): array {
    $manager = getMongoManager();
    $query = new MongoDB\Driver\Query($filter, $options);
    $cursor = $manager->executeQuery(mongo_namespace($collection), $query);
    $results = [];
    foreach ($cursor as $doc) {
        $results[] = json_decode(json_encode($doc), true);
    }
    return $results;
}

/**
 * Find single document matching filter
 */
function mongo_find_one(string $collection, array $filter = [], array $options = []): ?array {
    $options['limit'] = 1;
    $results = mongo_find($collection, $filter, $options);
    return !empty($results) ? $results[0] : null;
}

/**
 * Count documents matching filter
 */
function mongo_count(string $collection, array $filter = []): int {
    $manager = getMongoManager();
    $cmd = [
        'count' => $collection,
        'query' => (object)$filter
    ];
    $command = new MongoDB\Driver\Command($cmd);
    $cursor = $manager->executeCommand(MONGO_DB_NAME, $command);
    $response = $cursor->toArray()[0];
    return (int)($response->n ?? 0);
}

/**
 * Insert single document
 */
function mongo_insert_one(string $collection, array $document): string {
    $manager = getMongoManager();
    $bulk = new MongoDB\Driver\BulkWrite();
    if (!isset($document['_id'])) {
        $document['_id'] = new MongoDB\BSON\ObjectId();
    }
    $bulk->insert($document);
    $result = $manager->executeBulkWrite(mongo_namespace($collection), $bulk);
    return (string)$document['_id'];
}

/**
 * Insert multiple documents
 */
function mongo_insert_many(string $collection, array $documents): int {
    if (empty($documents)) return 0;
    $manager = getMongoManager();
    $bulk = new MongoDB\Driver\BulkWrite();
    foreach ($documents as $doc) {
        if (!isset($doc['_id'])) {
            $doc['_id'] = new MongoDB\BSON\ObjectId();
        }
        $bulk->insert($doc);
    }
    $result = $manager->executeBulkWrite(mongo_namespace($collection), $bulk);
    return $result->getInsertedCount();
}

/**
 * Update single document
 */
function mongo_update_one(string $collection, array $filter, array $update, array $options = []): int {
    $manager = getMongoManager();
    $bulk = new MongoDB\Driver\BulkWrite();
    $opts = array_merge(['multi' => false, 'upsert' => false], $options);
    $bulk->update($filter, $update, $opts);
    $result = $manager->executeBulkWrite(mongo_namespace($collection), $bulk);
    return $result->getModifiedCount() + $result->getUpsertedCount();
}

/**
 * Update multiple documents
 */
function mongo_update_many(string $collection, array $filter, array $update, array $options = []): int {
    $manager = getMongoManager();
    $bulk = new MongoDB\Driver\BulkWrite();
    $opts = array_merge(['multi' => true, 'upsert' => false], $options);
    $bulk->update($filter, $update, $opts);
    $result = $manager->executeBulkWrite(mongo_namespace($collection), $bulk);
    return $result->getModifiedCount() + $result->getUpsertedCount();
}

/**
 * Delete single document
 */
function mongo_delete_one(string $collection, array $filter): int {
    $manager = getMongoManager();
    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->delete($filter, ['limit' => 1]);
    $result = $manager->executeBulkWrite(mongo_namespace($collection), $bulk);
    return $result->getDeletedCount();
}

/**
 * Delete multiple documents
 */
function mongo_delete_many(string $collection, array $filter): int {
    $manager = getMongoManager();
    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->delete($filter, ['limit' => 0]);
    $result = $manager->executeBulkWrite(mongo_namespace($collection), $bulk);
    return $result->getDeletedCount();
}

/**
 * Execute aggregate pipeline
 */
function mongo_aggregate(string $collection, array $pipeline = []): array {
    $manager = getMongoManager();
    $cmd = [
        'aggregate' => $collection,
        'pipeline' => $pipeline,
        'cursor' => new stdClass()
    ];
    $command = new MongoDB\Driver\Command($cmd);
    $cursor = $manager->executeCommand(MONGO_DB_NAME, $command);
    $results = [];
    foreach ($cursor as $doc) {
        $results[] = json_decode(json_encode($doc), true);
    }
    return $results;
}

/**
 * Atomic Auto-Increment integer ID generator for collections
 */
function mongo_next_id(string $collection): int {
    $manager = getMongoManager();
    $cmd = [
        'findAndModify' => 'counters',
        'query' => ['_id' => $collection],
        'update' => ['$inc' => ['seq' => 1]],
        'new' => true,
        'upsert' => true
    ];
    $command = new MongoDB\Driver\Command($cmd);
    $res = $manager->executeCommand(MONGO_DB_NAME, $command)->toArray()[0];
    return (int)($res->value->seq ?? 1);
}

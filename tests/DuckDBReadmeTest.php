<?php

use DuckDb\DuckDBConnection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;

class Resolver implements ConnectionResolverInterface
{
    public function __construct(private DuckDBConnection $connection) {}
    public function connection($connection = null)
    {
        return $this->connection;
    }
    public function getDefaultConnection() {}
    public function setDefaultConnection($name) {}
}

class Person extends Model
{
    protected $guarded = [];
}

class Event extends Model
{
    protected $connection = 'duckdb';
    protected $table = 'events';

    protected function person(): Attribute
    {
        return Attribute::get(static fn($person) => new Person($person));
    }
    protected function persons(): Attribute
    {
        return Attribute::get(static fn($persons) => collect($persons)->map(static fn($values) => new Person($values)));
    }
}

class TestCsv extends Model
{
    protected $connection = 'duckdb';
    protected $table = '-';
}

class LogsJson extends Model
{
    protected $connection = 'duckdb';
    protected $table = '-';
}

it('verifies examples from readme', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->getSchemaBuilder()->create('events', function (Blueprint $table) {
        $table->id();
        $table->string('category');
        $table->decimal('amount', 12, 2);
        $table->json('tags')->nullable();
        $table->timestamps();
    });

    $connection->table('events')->insert([[
        'category' => 'conference',
        'amount' => 42.21,
        'tags' => ['Hello', 'DuckDB'],
        'created_at' => '2026-01-02 03:04:05',
        'updated_at' => '2026-02-03 04:05:06',
    ]]);

    $result = $connection->query()
        ->selectExpression("date_trunc('week', created_at)", 'week')
        ->selectExpression('sum(amount)', 'revenue')
        ->selectExpression('histogram(tags)', 'tags')
        ->from('events')
        ->groupBy('week')
        ->orderBy('week')
        ->get();

    expect($result)->toHaveCount(1)
        ->and($result->first()->week)->toBe('2025-12-29 00:00:00')
        ->and($result->first()->revenue)->toBe(42.21)
        ->and($result->first()->tags)->toBe(['Hello, DuckDB' => 1]);

    Event::setConnectionResolver(new Resolver($connection));
    $event = new Event();
    $event->category = 'conference';
    $event->amount = 42.21;
    $event->tags = ['Hello', 'DuckDB'];
    $event->save();

    expect($event->id)->not->toBeNull()
        ->and($event->category)->toBe('conference')
        ->and($event->amount)->toBe(42.21);

    $events = Event::where('created_at', '>=', '2026-01-01')->get();
    expect($events)->toHaveCount(2);

    $connection->getSchemaBuilder()->dropIfExists('events');
    $connection->getSchemaBuilder()->dropSequence('seq_events_id');
    $sequences = $connection->getPdo()->query("select * from duckdb_sequences()")->fetchAll(PDO::FETCH_ASSOC);
    expect($sequences)->toBeEmpty();

    $connection->getSchemaBuilder()->createSequence('seq_events_id', 1, 1);
    $sequences = $connection->getPdo()->query("select * from duckdb_sequences()")->fetchAll(PDO::FETCH_ASSOC);
    expect($sequences)->not->toBeEmpty();
})->skip(! method_exists(Builder::class, 'selectExpression'));

it('verifies examples from readme, csv files', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));

    $list = [
        ['aaa', 'bbb', 'ccc'],
        ['123', '456', '789'],
        ['ddd', 'eee', 'fff'],
    ];
    $tmpFile = sys_get_temp_dir() . '/test.csv';

    $fp = fopen($tmpFile, 'w');
    foreach ($list as $fields) {
        fputcsv($fp, $fields, ',', '"', "");
    }
    fclose($fp);

    $result = $connection->query()
        ->select('aaa')
        ->from($tmpFile)
        ->get()
        ->toArray();
    expect((array) $result[0])->toBe(['aaa' => '123']);
    expect((array) $result[1])->toBe(['aaa' => 'ddd']);

    TestCsv::setConnectionResolver(new Resolver($connection));
    $testCsv = new TestCsv();
    $testCsv->setTable($tmpFile);
    $result = $testCsv->newQuery()->select('aaa')->get()->toArray();
    expect($result[0])->toBe(['aaa' => '123']);
    expect($result[1])->toBe(['aaa' => 'ddd']);
});

it('verifies examples from readme, json files', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));

    $tmpFile = sys_get_temp_dir() . '/logs.json';
    $tmpFileParquet = sys_get_temp_dir() . '/logs_json.parquet';

    file_put_contents($tmpFile, json_encode(['log' => 'log text']) . PHP_EOL, FILE_APPEND);
    file_put_contents($tmpFile, json_encode(['log' => 'log text 2']) . PHP_EOL, FILE_APPEND);

    $result = $connection->query()
        ->select('log')
        ->from($tmpFile)
        ->get()
        ->toArray();
    expect((array) $result[0])->toBe(['log' => 'log text']);
    expect((array) $result[1])->toBe(['log' => 'log text 2']);

    $connection->statement("COPY (SELECT * FROM '{$tmpFile}') TO '{$tmpFileParquet}' (COMPRESSION zstd)");

    $result = $connection->query()
        ->select('log')
        ->from($tmpFileParquet)
        ->get()
        ->toArray();

    expect((array) $result[0])->toBe(['log' => 'log text']);
    expect((array) $result[1])->toBe(['log' => 'log text 2']);

    LogsJson::setConnectionResolver(new Resolver($connection));
    $logsJson = new LogsJson();
    $logsJson->setTable($tmpFile);
    $result = $logsJson->newQuery()->select('log')->get()->toArray();
    expect($result[0])->toBe(['log' => 'log text']);
    expect($result[1])->toBe(['log' => 'log text 2']);
});

it('verifies special schema types with query builder', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));

    $connection->getSchemaBuilder()->create('events', function (Blueprint $table) {
        $table->id();
        $table->rawColumn('categories', 'varchar[]');
        $table->rawColumn('numbers', 'integer[]');
        $table->rawColumn('person', 'STRUCT(v VARCHAR, i INTEGER, va VARCHAR[], d DECIMAL)');
        $table->rawColumn('persons', 'STRUCT(v VARCHAR, i INTEGER, va VARCHAR[], d DECIMAL)[]');
    });

    $person = new Person();
    $person->v = 'foo';
    $person->i = 42;
    $person->va = ['foo', 'bar'];
    $person->d = 42.21;

    $connection->table('events')->insert([[
        'categories' => ['foo', 'bar'],
        'numbers' => [42, 21],
        'person' => $person,
        'persons' => [$person],
    ]]);

    $result = $connection->query()
        ->from('events')
        ->get()
        ->toArray();

    expect((array) $result[0])->toBe(
        ['id' => 1, 'categories' => ['foo', 'bar'], 'numbers' => [42, 21],
            'person' => ['v' => 'foo', 'i' => 42, 'va' => ['foo', 'bar'], 'd' => 42.21],
            'persons' => [['v' => 'foo', 'i' => 42, 'va' => ['foo', 'bar'], 'd' => 42.21]],
        ]
    );
});

it('verifies special schema types with eloquent', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    Event::setConnectionResolver(new Resolver($connection));

    $connection->getSchemaBuilder()->create('events', function (Blueprint $table) {
        $table->id();
        $table->rawColumn('categories', 'varchar[]');
        $table->rawColumn('numbers', 'integer[]');
        $table->rawColumn('number', 'integer');
        $table->rawColumn('person', 'STRUCT(v VARCHAR, i INTEGER, va VARCHAR[], d DECIMAL)');
        $table->rawColumn('persons', 'STRUCT(v VARCHAR, i INTEGER, va VARCHAR[], d DECIMAL)[]');
        $table->timestamps();
    });

    $person = new Person();
    $person->v = 'foo';
    $person->i = 42;
    $person->va = ['foo', 'bar'];
    $person->d = 42.21;

    $event = new Event();
    $event->number = 41;
    $event->categories = ['foo', 'bar'];
    $event->numbers = [42, 21];
    $event->person = $person;
    $event->persons = [$person];
    $event->save();

    $event = Event::first();

    $person = $event->person;
    expect($person)->toBeInstanceOf(Person::class)
        ->and($event->person)->toBe($person)
        ->and($person->toArray())->toBe(['v' => 'foo', 'i' => 42, 'va' => ['foo', 'bar'], 'd' => 42.21]);

    $persons = $event->persons;
    expect($persons[0])->toBeInstanceOf(Person::class)
        ->and($event->persons)->toBe($persons)
        ->and($persons[0]->toArray())->toBe(['v' => 'foo', 'i' => 42, 'va' => ['foo', 'bar'], 'd' => 42.21]);
});

it('verifies parquet read and write', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));

    $tmpFileParquet = sys_get_temp_dir() . '/table1.parquet';

    $connection->getSchemaBuilder()->create('table1', function (Blueprint $table) {
        $table->id();
        $table->string('text');
        $table->json('data');
    });
    $connection->table('table1')->insert([[
        'text' => 'Hello DuckDB 🦆',
        'data' => ['foo' => 'bar', 'baz' => 42],
    ]]);
    $connection->statement("COPY (SELECT * FROM table1) TO '{$tmpFileParquet}' (COMPRESSION zstd)");

    $result = $connection->query()
        ->from($tmpFileParquet)
        ->get()
        ->toArray();
    expect((array) $result[0])->toBe(['id' => 1, 'text' => 'Hello DuckDB 🦆', 'data' => ['foo' => 'bar', 'baz' => 42]]);
});

it('verifies last insert id', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));

    $connection->getSchemaBuilder()->create('table1', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });

    expect($connection->table('table1')->insertGetId(['name' => 'Foo']))->toBe(1);
    expect($connection->table('table1')->insertGetId(['name' => 'Bar']))->toBe(2);
});

it('verifies csv data import', function () {
    $list = [
        ['aaa', 'bbb'],
        ['123', '456'],
        ['aaa', 'bbb'],
    ];
    $tmpFileCsv = sys_get_temp_dir() . '/test.csv';
    $fp = fopen($tmpFileCsv, 'w');
    foreach ($list as $fields) {
        fputcsv($fp, $fields, ',', '"', "");
    }
    fclose($fp);

    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->statement("CREATE TABLE test_csv AS SELECT * FROM '{$tmpFileCsv}'"); // create schema + import data
    $connection->statement("INSERT INTO test_csv SELECT * FROM '{$tmpFileCsv}'"); // only import data

    $result = $connection->select('SHOW test_csv');

    expect((array) $result[0])->toBe(['column_name' => 'aaa', 'column_type' => 'VARCHAR', 'null' => 'YES', 'key' => null, 'default' => null, 'extra' => null]);
    expect((array) $result[1])->toBe(['column_name' => 'bbb', 'column_type' => 'VARCHAR', 'null' => 'YES', 'key' => null, 'default' => null, 'extra' => null]);
});

it('verifies vector similarity search', function () {
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->unprepared('INSTALL vss; LOAD vss');

    $connection->getSchemaBuilder()->create('events', function (Blueprint $table) {
        $table->id();
        $table->vector('embeddings', 3);
        $table->vectorIndex('embeddings');
    });
    $connection->table('events')->insert([
        ['id' => 1, 'embeddings' => [1, 2, 3]],
        ['id' => 2, 'embeddings' => [4, 5, 6]],
    ]);
    $connection->table('events')->where('id', 2)->delete();
    $connection->unprepared("PRAGMA hnsw_compact_index('events_embeddings_vectorindex')"); // after delete
    $results = $connection->table('events')
        ->select('id')
        ->selectVectorDistance('embeddings', [1.1, 2.1, 3.1], 'distance')
        ->where('distance', '<=', 0.01)
        ->orderBy('distance')
        ->get();
    expect($results->count())->toBe(1);
    expect($results->first()->distance)->toEqualWithDelta(0.0001408, 0.0000001);
})->skip(! method_exists(Blueprint::class, 'vectorIndex'));

it('verifies read and write excel files', function () {
    $tmpFileXlsx = sys_get_temp_dir() . '/test.xlsx';
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->unprepared('INSTALL excel; LOAD excel');
    $connection->unprepared('CREATE TABLE table1 (id INTEGER, text VARCHAR, amount DECIMAL(10, 2))');
    $connection->table('table1')->insert(['id' => 1, 'text' => 'Hello Excel 🦆', 'amount' => 42.21]);
    $connection->unprepared(sprintf("COPY (SELECT * FROM table1) TO '%s'", $tmpFileXlsx));

    $result = $connection->query()
        ->from($tmpFileXlsx)
        ->get()
        ->toArray();
    expect((array) $result[0])->toBe(['A1' => 1.0, 'B1' => 'Hello Excel 🦆', 'C1' => 42.21]);
});

it('verifies read data from private rest api', function () {
    $url = 'https://mockhttp.org/headers';
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->unprepared('SET force_download=true');
    $connection->unprepared("CREATE SECRET http_auth (TYPE http, SCOPE '{$url}', BEARER_TOKEN 'some secret')");
    $result = $connection->query()
        ->select('*')
        ->fromRaw("read_json('{$url}?foo=bar')")
        ->get();
    expect($result[0]->headers['authorization'])->toBe('Bearer some secret');
});

it('verifies quack protocol', function () {
    $server = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $server->unprepared("CALL quack_serve('quack:127.0.0.1:9494', token='secret', disable_ssl=true)");

    if (version_compare(phpversion('pdo_duckdb'), '2.0', '>=')) {
        $client = new DuckDBConnection(static fn() => new PDO('duckdb::memory:', null, null, [
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::DUCKDB_ATTR_INIT_COMMAND => "ATTACH 'quack:127.0.0.1:9494' AS remote (TOKEN 'secret'); CONNECT remote;",
        ]));
        $client->unprepared('CREATE TABLE IF NOT EXISTS table1 (v VARCHAR, v2 VARCHAR)');
        $client->statement("INSERT INTO table1 VALUES (?, ?)", ['foo', 'bar']);
    } else {
        $client = new DuckDBConnection(static fn() => new PDO('duckdb::memory:', null, null, [
            PDO::DUCKDB_ATTR_INIT_COMMAND => "ATTACH 'quack:127.0.0.1:9494' AS remote (TOKEN 'secret'); USE remote;",
        ]));
        $client->unprepared('CREATE TABLE IF NOT EXISTS table1 (v VARCHAR, v2 VARCHAR)');
        $client->unprepared("INSERT INTO table1 VALUES ('foo', 'bar')");
    }

    $result = $client->select('SELECT * FROM table1');
    expect((array) $result[0])->toBe(['v' => 'foo', 'v2' => 'bar']);
    $result2 = $server->select('SELECT * FROM table1');
    expect((array) $result2[0])->toBe(['v' => 'foo', 'v2' => 'bar']);

    $server->unprepared("CALL quack_stop('quack:127.0.0.1:9494')");
});

it('verifies bulk data insertion', function () {
    $data = [];
    for ($i = 0; $i < 100; $i++) {
        $data[] = ['i1' => $i, 'v1' => 'foo' . $i];
    }
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->unprepared('CREATE TABLE t1 (i1 integer, v1 varchar)');
    $connection->unprepared("INSERT INTO t1 SELECT value->>'i1', value->>'v1' FROM json_each('" . json_encode($data) . "')");

    $result = $connection->query()
        ->selectExpression('count(*)', 'count')
        ->from('t1')
        ->first();
    expect($result->count)->toBe(100);

    $data = [];
    for ($i = 0; $i < 100; $i++) {
        $data[] = [$i, 'foo' . $i];
    }
    $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
    $connection->unprepared('CREATE TABLE t2 (i1 integer, v1 varchar)');
    $connection->unprepared("INSERT INTO t2 SELECT value->>0, value->>1 FROM json_each('" . json_encode($data) . "')");

    $result = $connection->query()
        ->selectExpression('count(*)', 'count')
        ->from('t2')
        ->first();
    expect($result->count)->toBe(100);
})->skip(! method_exists(Builder::class, 'selectExpression'));

it('verifies backup and restore from readme', function () {
    $dir = sys_get_temp_dir() . '/duckdb_readme_' . uniqid();
    mkdir($dir);
    $db = new DuckDBConnection(static fn() => new PDO("duckdb:{$dir}/my_database.duckdb"));
    $db->unprepared('CREATE TABLE t1 AS FROM generate_series(1000)');
    $db->unprepared("ATTACH '{$dir}/backup.duckdb' AS backup");
    $db->unprepared('COPY FROM DATABASE my_database TO backup');
    $db->unprepared('DETACH backup');
    $backup = new DuckDBConnection(static fn() => new PDO("duckdb:{$dir}/backup.duckdb"));
    expect($backup->scalar('SELECT count(*) from t1'))->toBe(1001);
    $db->unprepared("EXPORT DATABASE '{$dir}/backup/' (FORMAT parquet, COMPRESSION zstd)");
    $restore = new DuckDBConnection(static fn() => new PDO("duckdb:{$dir}/my_database_restore.duckdb"));
    $restore->unprepared("IMPORT DATABASE '{$dir}/backup/'");
    expect($restore->scalar('SELECT count(*) from t1'))->toBe(1001);
});

it('verifies data-at-rest encryption from readme', function () {
    $tmpFile = tempnam(sys_get_temp_dir(), 'encrypted') . '.db';
    $db = new DuckDBConnection(static fn() => new PDO('duckdb::memory:', null, null, [
        PDO::DUCKDB_ATTR_INIT_COMMAND => "ATTACH '{$tmpFile}' AS encrypted (ENCRYPTION_KEY 'secret'); USE encrypted;",
    ]));
    $db->unprepared('create table t1 (i1 integer)');
    $result = $db->select("select database_name from duckdb_databases() where database_name = 'encrypted'");
    expect($result[0]->database_name)->toBe('encrypted');
    unlink($tmpFile);
});

it('verifies parquet encryption from readme', function () {
    $parquetFile = sys_get_temp_dir() . '/encrypted.parquet';
    $key = '01234567890123456789012345678912'; // 32 bytes = AES-256
    $db = new DuckDBConnection(static fn() => new PDO('duckdb::memory:'));
    $db->unprepared("COPY (SELECT 42 as n) TO '{$parquetFile}' (encryption_config {footer_key_value: '{$key}'})");
    $result = $db->query()
        ->fromRaw("read_parquet('{$parquetFile}', encryption_config = {footer_key_value: '{$key}'})")
        ->get();
    expect((array) $result[0])->toBe(['n' => 42]);
    unlink($parquetFile);
});

it('verifies concurrent queries with fibers from readme', function () {
    $start = microtime(true);
    $fibers = [];
    for ($i = 0; $i < 8; $i++) {
        $fiber = new Fiber(function () use ($i): int {
            $connection = new DuckDBConnection(static fn() => new PDO('duckdb::memory:conn1'));
            $connection->select('select sleep_ms(600)');
            $connection->disconnect();
            return $i;
        });
        $fiber->start();
        $fibers[] = $fiber;
    }
    do {
        $pending = false;
        foreach ($fibers as $fiber) {
            if ($fiber->isSuspended()) {
                $fiber->resume();
                $pending = true;
            }
        }
    } while ($pending);
    $results = [];
    foreach ($fibers as $fiber) {
        $results[] = $fiber->getReturn();
    }
    $elapsed = microtime(true) - $start;
    expect($results)->toBe(range(0, 7));
    expect($elapsed)->toBeLessThan(1.0);
});

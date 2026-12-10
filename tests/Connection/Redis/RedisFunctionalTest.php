<?php

namespace Bdf\Queue\Connection\Redis;

use Bdf\Queue\Message\Message;
use Bdf\Queue\Message\QueuedMessage;
use Bdf\Queue\Message\QueueEnvelope;
use Bdf\Queue\Message\TopicEnvelope;
use Bdf\Queue\Serializer\JsonSerializer;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function fsockopen;
use function getenv;
use function microtime;
use function pcntl_exec;
use function pcntl_fork;
use function uniqid;
use function usleep;

class RedisFunctionalTest extends TestCase
{
    protected RedisConnection $connection;

    protected function setUp(): void
    {
        $config = $this->redisConfig();

        if (@fsockopen($config['host'], $config['port']) === false) {
            $this->markTestSkipped('Redis is not running');
        }

        $this->connection = new RedisConnection('test', new JsonSerializer());
        $this->connection->setConfig($config);
    }

    protected function tearDown(): void
    {
        $this->connection->connect()->del('queues');
        $this->connection->close();
    }

    protected function redisConfig(): array
    {
        $host = getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = getenv('REDIS_PORT') ?: 6379;

        return [
            'host' => $host,
            'port' => $port,
            'prefix' => 'test_queues:'.uniqid().':',
        ];
    }

    public function test_connect()
    {
        $this->assertInstanceOf(PhpRedis::class, $this->connection->connect());
    }

    public function test_declare_delete_queue()
    {
        $this->connection->declareQueue('new_queue');
        $this->assertContains('new_queue', $this->connection->connect()->sMembers('queues'));
        $this->connection->deleteQueue('new_queue');
        $this->assertNotContains('new_queue', $this->connection->connect()->sMembers('queues'));
    }

    public function test_queue_push_pop()
    {
        $queue = $this->connection->queue();

        $this->connection->declareQueue('target');

        $this->assertSame(0, $queue->count('target'));
        $this->assertSame(['queues' => [
            [
                'queue' => 'target',
                'jobs in queue' => 0,
                'delayed' => 0,
            ],
        ]], $queue->stats());

        $message1 = (new Message(['foo' => 'bar']))->setQueue('target');
        $message2 = (new Message(['foo' => 'baz']))->setQueue('target');

        $queue->push($message1);
        $this->assertSame(1, $queue->count('target'));
        $queue->push($message2);
        $this->assertSame(2, $queue->count('target'));
        $this->assertSame(['queues' => [
            [
                'queue' => 'target',
                'jobs in queue' => 2,
                'delayed' => 0,
            ],
        ]], $queue->stats());

        $pop1 = $queue->pop('target');
        $this->assertSame(1, $queue->count('target'));

        $this->assertInstanceOf(QueueEnvelope::class, $pop1);
        $this->assertSame($this->connection, $pop1->connection());
        $this->assertInstanceOf(QueuedMessage::class, $pop1->message());
        $this->assertSame('target', $pop1->message()->queue());
        $this->assertSame(['foo' => 'bar'], $pop1->message()->data());
        $this->assertEqualsWithDelta(new DateTimeImmutable(), $pop1->message()->queuedAt(), 0.01);

        $pop1->acknowledge(); // No-op

        $pop2 = $queue->pop('target');
        $this->assertSame(0, $queue->count('target'));
        $this->assertSame(['foo' => 'baz'], $pop2->message()->data());

        $time = microtime(true);
        $this->assertNull($queue->pop('target', 1));
        $this->assertEqualsWithDelta(1, microtime(true) - $time, 0.1);

        $pop2->reject(true);
        $this->assertSame(1, $queue->count('target'));
        $this->assertSame(['foo' => 'baz'], $queue->pop('target')->message()->data());
    }

    public function test_push_pop_delayed()
    {
        $queue = $this->connection->queue();

        $this->connection->declareQueue('with_delay');

        $this->assertSame(0, $queue->count('with_delay'));
        $this->assertSame(['queues' => [
            [
                'queue' => 'with_delay',
                'jobs in queue' => 0,
                'delayed' => 0,
            ],
        ]], $queue->stats());

        $message1 = (new Message(['foo' => 'bar']))->setDelay(2)->setQueue('with_delay');
        $queue->push($message1);
        $time = microtime(true);

        $this->assertSame(0, $queue->count('with_delay'));
        $this->assertSame(1, $queue->countDelayed('with_delay'));
        $this->assertSame(['queues' => [
            [
                'queue' => 'with_delay',
                'jobs in queue' => 0,
                'delayed' => 1,
            ],
        ]], $queue->stats());
        $this->assertNull($queue->pop('with_delay', 1));

        // Wait for the delay to be reached
        usleep(2_000_000 - (int) ((microtime(true) - $time) * 1_000_000) + 100_000);

        $pop = $queue->pop('with_delay');
        $this->assertSame(0, $queue->count('with_delay'));
        $this->assertSame(0, $queue->countDelayed('with_delay'));
        $this->assertInstanceOf(QueueEnvelope::class, $pop);
        $this->assertSame(['foo' => 'bar'], $pop->message()->data());
    }

    public function test_topic()
    {
        /** @var list<TopicEnvelope> $received */
        $received = [];

        $topic = $this->connection->topic();
        $topic->subscribe(['foo.*'], function (TopicEnvelope $envelope) use (&$received) {
            $received[] = $envelope;
        });

        $this->runInBackground(function () use ($topic) {
            usleep(100_000); // Wait for the subscriber to be up

            $topic->publish((new Message(['foo' => 'bar']))->setTopic('foo.bar'));
            $topic->publish((new Message(['foo' => 'baz']))->setTopic('foo.baz'));
            $topic->publish((new Message(['other' => 123]))->setTopic('other'));
        });

        $this->assertSame(2, $topic->consume(2));
        $this->assertCount(2, $received);
        $this->assertSame($this->connection, $received[0]->connection());
        $this->assertSame('foo.bar', $received[0]->message()->topic());
        $this->assertSame(['foo' => 'bar'], $received[0]->message()->data());
        $this->assertSame($this->connection, $received[1]->connection());
        $this->assertSame('foo.baz', $received[1]->message()->topic());
        $this->assertSame(['foo' => 'baz'], $received[1]->message()->data());
    }

    private function runInBackground(Closure $callback): void
    {
        $pid = pcntl_fork();

        if ($pid !== 0) {
            return;
        }

        $callback();
        pcntl_exec('/usr/bin/true'); // Use exec to ensure that shutdown function will not be called
        exit; // Should not be call : exec replace the current process
    }
}

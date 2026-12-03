<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\libdb\thread;

use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\driver\DriverFactory;
use kim\present\libdb\SqlException;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperHandlerEntry;
use pocketmine\thread\Thread;

/**
 * A thread that owns one database connection and runs the queries it is given, one at a time, in order.
 *
 * Jobs travel through `$input` and results through `$output` (shared by all workers) as serialized strings, see
 * {@link JobCodec}. The worker waits on `$input` and the main thread waits on `$output`; both sides change the
 * array and notify inside synchronized(), so a wakeup can never be lost between the check and the wait.
 *
 * @internal
 */
final class SqlWorker extends Thread{
    /** @var ThreadSafeArray<int, string> */
    private ThreadSafeArray $input;
    private bool $stopped = false;
    /** The Composer autoloader that loaded libdb in the server thread, "" when there is none (see AutoloaderLocator). */
    private string $autoloader;

    /**
     * @param ThreadSafeArray<int, string> $output
     */
    public function __construct(
        private string $config,
        private ThreadSafeArray $output,
        private SleeperHandlerEntry $sleeperEntry
    ){
        $this->input = new ThreadSafeArray();
        $this->autoloader = AutoloaderLocator::locate(self::class) ?? "";
    }

    /** Hands a job (see {@link JobCodec::encodeJob()}) to the worker. */
    public function enqueue(string $job) : void{
        $this->input->synchronized(function() use ($job) : void{
            $this->input[] = $job;
            $this->input->notify();
        });
    }

    /** Asks the worker to finish the queued jobs and exit. Use {@link quit()} afterwards to join it. */
    public function stop() : void{
        $this->input->synchronized(function() : void{
            $this->stopped = true;
            $this->input->notify();
        });
    }

    protected function onRun() : void{
        if($this->autoloader !== ""){
            require_once $this->autoloader;
        }
        $notifier = $this->sleeperEntry->createNotifier();
        $driver = null;
        while(($job = $this->nextJob()) !== null){
            $id = JobCodec::jobId($job);
            $sql = "";
            try{
                [$id, $work, $wrap] = JobCodec::decodeAnyJob($job);
                $sql = is_array($work) ? ($work[0]->sql ?? "") : $work->sql;
                $driver ??= DriverFactory::create(DatabaseConfig::fromSerialized($this->config));
                $message = is_array($work)
                    ? JobCodec::encodeBatchSuccess($id, $driver->executeBatch($work, $wrap))
                    : JobCodec::encodeSuccess($id, $driver->execute($work));
            }catch(SqlException $e){
                $message = JobCodec::encodeFailure(
                    $id,
                    $e->getDriverMessage(),
                    $e->getSql() !== "" ? $e->getSql() : $sql,
                    $e->getErrorCode(),
                    $e->isTransient(),
                    $e->isOutcomeUnknown()
                );
            }catch(\Throwable $e){
                $message = JobCodec::encodeFailure($id, $e::class . ": " . $e->getMessage(), $sql);
            }
            if($id < 0){
                //not even the id could be read, so nobody can be told; the job is dropped instead of killing the worker
                continue;
            }
            $this->output->synchronized(function() use ($message) : void{
                $this->output[] = $message;
                $this->output->notify();
            });
            $notifier->wakeupSleeper();
        }
        $driver?->close();
    }

    /** Blocks until a job is available, and returns null once the worker is stopped and the queue is empty. */
    private function nextJob() : ?string{
        return $this->input->synchronized(function() : ?string{
            while(true){
                $job = $this->input->shift();
                if($job !== null){
                    return $job;
                }
                if($this->stopped){
                    return null;
                }
                $this->input->wait();
            }
        });
    }
}

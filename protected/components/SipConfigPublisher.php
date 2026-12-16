<?php

final class SipConfigPublisher
{
    private $directory;

    public function __construct($directory)
    {
        $this->directory = $directory;
    }

    private function failure($file)
    {
        throw new RuntimeException(Yii::t('zii', 'Unable to write Asterisk configuration file "{file}".', ['{file}' => $file]));
    }

    private function temporaryFile($prefix)
    {
        $path = @tempnam($this->directory, $prefix);
        // tempnam can silently fall back to the system temporary directory.
        if ($path === false || dirname($path) !== realpath($this->directory)) {
            if ($path !== false) {
                @unlink($path);
            }
            $this->failure($this->directory);
        }
        return $path;
    }

    private function stage($destination, $contents)
    {
        $temp = $this->temporaryFile('.config-');
        if (@file_put_contents($temp, $contents) !== strlen($contents)
            || filesize($temp) !== strlen($contents)
            || ! @chmod($temp, 0640)
            || filegroup($temp) !== filegroup($this->directory)) {
            @unlink($temp);
            $this->failure($destination);
        }
        return $temp;
    }

    private function publishPair(array $staged)
    {
        // Publish the smaller voicemail file first. Keep a copy for rollback
        // because a web worker may not be allowed to hard-link a root-owned file.
        list($first, $second) = array_keys($staged);
        $backup = null;
        if (is_file($first)) {
            $previous = @file_get_contents($first);
            if ($previous === false || strlen($previous) !== filesize($first)) {
                $this->failure($first);
            }
            $backup = $this->stage($first, $previous);
        }

        if (! @rename($staged[$first], $first)) {
            if ($backup !== null) {
                @unlink($backup);
            }
            $this->failure($first);
        }
        if (! @rename($staged[$second], $second)) {
            if ($backup === null ? ! @unlink($first) : ! @rename($backup, $first)) {
                $this->failure($first);
            }
            $this->failure($second);
        }
        if ($backup !== null) {
            @unlink($backup);
        }
    }

    public function generate(callable $render, callable $reload)
    {
        // The directory inode stays fixed across renames. Each committed edit
        // registers before waiting, so one snapshot can serve queued callers.
        $lock = @fopen($this->directory, 'r');
        if (! $lock) {
            $this->failure($this->directory);
        }
        $request = null;
        $staged = [];
        try {
            $request = $this->temporaryFile('.pending-');
            if (! flock($lock, LOCK_EX)) {
                $this->failure($this->directory);
            }
            clearstatcache();
            if (! file_exists($request)) {
                return;
            }
            $batch = glob($this->directory . '/.pending-*');
            if ($batch === false) {
                $this->failure($this->directory);
            }

            $files = $render();
            if (count($files) !== 2) {
                $this->failure($this->directory);
            }
            foreach ($files as $name => $contents) {
                $destination = $this->directory . '/' . $name;
                if (is_link($destination) || (file_exists($destination) && ! is_file($destination))) {
                    $this->failure($destination);
                }
                $staged[$destination] = $this->stage($destination, $contents);
            }
            $this->publishPair($staged);
            $staged = [];

            if ($reload()) {
                foreach ($batch as $pending) {
                    @unlink($pending);
                }
            }
        } finally {
            foreach ($staged as $temp) {
                @unlink($temp);
            }
            if ($request !== null) {
                @unlink($request);
            }
            fclose($lock);
        }
    }
}

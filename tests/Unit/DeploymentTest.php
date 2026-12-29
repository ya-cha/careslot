<?php

use Symfony\Component\Process\Process;

it('records a release only after a healthy deployment', function (int $health) {
    $script = file_get_contents(dirname(__DIR__, 2).'/update-careslot.sh');
    $start = strpos($script, 'as_app "$php" artisan queue:restart');
    $end = strpos($script, 'maintenance_started=0', $start);
    $release = sys_get_temp_dir().'/careslot-'.bin2hex(random_bytes(8));
    mkdir($release);
    try {
        $process = new Process(['bash', '-ec', <<<'BASH'
            release=$1
            app=$1
            commit=abc
            health=$2
            php=php
            domain=localhost
            as_app() { :; }
            systemctl() { :; }
            ln() { :; }
            mv() { :; }
            chown() { :; }
            curl() { return "$health"; }

            BASH.substr($script, $start, $end - $start), 'deploy', $release, (string) $health]);
        expect($process->run())->toBe($health);
        expect(is_file($release.'/.deployed-commit'))->toBe($health === 0);
    } finally {
        if (is_file($release.'/.deployed-commit')) {
            unlink($release.'/.deployed-commit');
        }
        rmdir($release);
    }
})->with([0, 22]);

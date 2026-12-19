<?php
namespace Kanboard\Plugin\Windowsill\Schema;

const VERSION = 1;

/** The per-user forecast and almanac cache (one row per user and kind); rows go with their user. */
function version_1($pdo)
{
    $pdo->exec('CREATE TABLE windowsill_cache (
        user_id INT NOT NULL,
        kind VARCHAR(16) NOT NULL,
        cache_key CHAR(64) NOT NULL,
        fetched_at BIGINT NOT NULL,
        payload TEXT NOT NULL,
        PRIMARY KEY (user_id, kind),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

<?php
declare(strict_types=1);

/** Locks shared across PHP workers through the configured MySQL server. */
final class DatabaseAdvisoryLock
{
    /** @param list<string> $scopes @return list<string>|null */
    public static function acquire(array $scopes, int $timeoutSeconds = 5): ?array
    {
        $timeoutSeconds = max(0, min(60, $timeoutSeconds));
        $names = [];
        foreach ($scopes as $scope) {
            if ($scope === '') continue;
            // MySQL lock names are limited to 64 characters. Hashes also keep
            // account names, IPs and transfer IDs out of MySQL process lists.
            $names[] = 'clouddrop:' . substr(hash('sha256', $scope), 0, 54);
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        $acquired = [];
        try {
            foreach ($names as $name) {
                $row = Database::getInstance()->fetchOne(
                    'SELECT GET_LOCK(?, ?) AS acquired',
                    [$name, $timeoutSeconds]
                );
                if ((int)($row['acquired'] ?? 0) !== 1) {
                    self::release($acquired);
                    return null;
                }
                $acquired[] = $name;
            }
            return $acquired;
        } catch (Throwable $exception) {
            self::release($acquired);
            throw $exception;
        }
    }

    /** @param list<string>|null $names */
    public static function release(?array $names): void
    {
        if ($names === null) return;
        foreach (array_reverse($names) as $name) {
            try {
                Database::getInstance()->fetchOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
            } catch (Throwable) {
                // Closing the PDO connection also releases any remaining locks.
            }
        }
    }
}

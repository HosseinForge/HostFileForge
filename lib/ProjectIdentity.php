<?php
declare(strict_types=1);

final class ProjectIdentity
{
    /** @return array<string, string> */
    public static function metadata(): array
    {
        static $identity = null;
        if ($identity === null) {
            $document = file_get_contents(__DIR__ . '/project.json');
            $identity = json_decode($document === false ? '' : $document, true, 4, JSON_THROW_ON_ERROR);
        }
        return $identity;
    }

    public static function name(): string
    {
        return self::metadata()['name'];
    }
}

<?php
declare(strict_types=1);

final class mcpcube_scopes
{
    const STAGES = [
        0 => ['mail.read'],
        1 => ['mail.flags','mail.drafts'],
        2 => ['mail.move','mail.folders','mail.trash','contacts.read','contacts.write'],
        3 => ['mail.send'],
        4 => ['mail.rules','mail.vacation'],
    ];

    public static function stage(): int
    {
        $mode = trim((string) @file_get_contents(RCUBE_CONFIG_DIR.'mcpcube-stage'));
        return preg_match('/^[0-4]$/D', $mode) ? (int) $mode : 0;
    }

    public static function available(): array
    {
        $path = RCUBE_CONFIG_DIR.'mcpcube-disabled';
        $disabled = file_exists($path) ? @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        if ($disabled === false) return ['mail.read'];
        $disabled = array_map('trim',$disabled);
        if (array_diff($disabled,array_merge(...self::STAGES))) return ['mail.read'];
        $enabled = array_merge(...array_slice(self::STAGES, 0, self::stage()+1));
        return array_values(array_diff($enabled, array_diff($disabled, ['mail.read'])));
    }

    public static function valid(string $stored): bool
    {
        $scopes = explode(',', $stored);
        return in_array('mail.read', $scopes, true) && !array_diff($scopes, array_merge(...self::STAGES))
            && count(array_unique($scopes)) === count($scopes);
    }

    public static function select(string $request, mixed $choices): string
    {
        if (!self::valid($request) || !is_array($choices) || array_filter($choices,'is_string') !== $choices
            || array_diff($choices, explode(',', $request)) || array_diff($choices, self::available())) {
            throw new RuntimeException('Invalid permissions');
        }
        return implode(',',array_intersect(self::available(),array_merge(['mail.read'],$choices)));
    }
}

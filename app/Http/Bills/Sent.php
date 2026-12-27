<?php

namespace App\Http\Bills;

use App\Invoicing\RequestKeys;
use Illuminate\Http\Request;

/**
 * What a form of the bill pages sent, read one way: a text (nothing when it is
 * no text), an id, amounts by id as they were typed, and the request key.
 */
final class Sent
{
    public static function text(Request $request, string $name): string
    {
        return is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
    }

    public static function id(string $typed): ?int
    {
        return ctype_digit($typed) && strlen($typed) < 19 ? (int) $typed : null;
    }

    /** The form's request key, or a new one when it has none that is one. */
    public static function key(Request $request, string $name = 'key'): string
    {
        $key = self::text($request, $name);

        return self::isKey($key) ? $key : RequestKeys::make();
    }

    public static function isKey(string $key): bool
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $key) === 1;
    }

    /** Texts by id: "apply[7]". @return array<int, string> */
    public static function byId(Request $request, string $name): array
    {
        $texts = [];
        $given = $request->input($name);

        foreach (is_array($given) ? $given : [] as $id => $typed) {
            if (self::id((string) $id) !== null) {
                $texts[(int) $id] = is_string($typed) ? trim($typed) : '';
            }
        }

        return $texts;
    }

    /**
     * Texts by id as hidden fields.
     *
     * @param  array<int, string|int>  $texts
     * @return array<string, string>
     */
    public static function hidden(string $name, array $texts): array
    {
        $hidden = [];

        foreach ($texts as $id => $text) {
            $hidden["{$name}[{$id}]"] = (string) $text;
        }

        return $hidden;
    }
}

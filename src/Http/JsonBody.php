<?php

declare(strict_types=1);

namespace Lyn\Http;

use Lyn\Runtime\RpcError;

/**
 * The JSON object a call to Studio's or the Admin Console's API sends, read by field: a field of the wrong type is a
 * 422 that names it, never PHP's conversion of it ((string) of a list is "Array", (int) of one is 1).
 *
 * @internal
 */
final class JsonBody
{
    /** @param array<array-key, mixed> $fields */
    private function __construct(private readonly array $fields)
    {
    }

    /** The request's body; an empty one has no fields. Invalid JSON, a list or a plain value: 400. */
    public static function of(Request $request, bool $required = false): self
    {
        $empty = trim($request->body, " \t\r\n") === '';
        $decoded = $empty ? [] : Request::decodeJson($request->body);
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded)) || ($empty && $required)) {
            throw new RpcError('Send a JSON object', 400);
        }
        return new self($decoded);
    }

    public function has(string $key): bool
    {
        return isset($this->fields[$key]);
    }

    /** Text (or a number, as text); '' when it is missing or null */
    public function text(string $key): string
    {
        $value = $this->fields[$key] ?? '';
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new RpcError("\"{$key}\" must be text", 422);
        }
        return (string) $value;
    }

    /** An id as it was sent, a number or text: "7" and 7 can be different ids. Null when it is missing, null or ''. */
    public function id(string $key = 'id'): int|string|null
    {
        $value = $this->fields[$key] ?? null;
        if ($value !== null && !is_string($value) && !is_int($value)) {
            throw new RpcError("\"{$key}\" must be an id: a whole number or text", 422);
        }
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    /** The id of a row whose ids count up from 1. Null when it is missing, null, '' or 0. */
    public function rowId(string $key = 'id'): ?int
    {
        $value = $this->id($key);
        if ($value === null || $value === 0) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false) {
            throw new RpcError("\"{$key}\" must be a whole number, 1 or more", 422);
        }
        return $number;
    }

    public function number(string $key, int $default, int $min, int $max): int
    {
        $value = $this->fields[$key] ?? $default;
        $number = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($number === false) {
            throw new RpcError("\"{$key}\" must be a whole number", 422);
        }
        return max($min, min($max, $number));
    }

    /** True only for true (also 1 and "1"): a field that switches something on must not do so by its type */
    public function flag(string $key): bool
    {
        $value = $this->fields[$key] ?? false;
        if (!in_array($value, [true, false, 0, 1, '0', '1', ''], true)) {
            throw new RpcError("\"{$key}\" must be true or false", 422);
        }
        return (bool) $value;
    }

    /**
     * A list of texts or numbers, as text; [] when it is missing or null.
     *
     * @return list<string>
     */
    public function texts(string $key): array
    {
        $list = $this->fields[$key] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw new RpcError("\"{$key}\" must be a list", 422);
        }
        return array_map(static function (mixed $value) use ($key): string {
            if (!is_string($value) && !is_int($value)) {
                throw new RpcError("\"{$key}\" must hold only texts and whole numbers", 422);
            }
            return (string) $value;
        }, $list);
    }

    /**
     * A list of row ids (see rowId()).
     *
     * @return list<int>
     */
    public function rowIds(string $key): array
    {
        return array_map(static fn (string $id): int => (new self(['id' => $id]))->rowId() ?? throw new RpcError("\"{$key}\" must hold ids", 422), $this->texts($key));
    }
}

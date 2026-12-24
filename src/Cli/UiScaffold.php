<?php

declare(strict_types=1);

namespace Lyn\Cli;

use Lyn\Auth;
use Lyn\Compiler\SourceFile;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Schema;
use Lyn\Dev\Profiler;
use Lyn\Project;
use Lyn\Ui\UiKit;
use ReflectionClass;
use RuntimeException;

/**
 * Generates full-stack, database-backed CRUD pages (with Advanced Paginated Table OR VirtualList mode)
 * directly from a Lyn ORM Model class or a `--fields` specification.
 */
final class UiScaffold
{
    /**
     * Generates a complete `.lyn` CRUD page with server functions (list/search/sort/paginate, save with validate(),
     * delete) and reactive UI.
     *
     * $modelOrName is an ORM model's class, a table's name, or a new thing's name. A table that is there is used as
     * it is: its own name and columns. In $project, a page that would break the build is not left behind.
     *
     * Without a table, $project also gets the migration that makes one with these fields, unless it has one already that
     * waits to be run. A page for the table of accounts is for the gate or role admin, unless $public.
     *
     * @param list<array{name: string, type: string, label: string, required: bool}>|null $fields
     * @return array{path: string, component: string, table: string, fields: list<array{name: string, type: string, label: string, required: bool}>, access: string, migration: ?string, migrate: bool}
     *         access: who may open the page ('public', 'user' or 'admin'); migration: the file written; migrate: whether
     *         the table waits for `lyn migrate`
     */
    public static function generateCrud(
        string $modelOrName,
        string $pagesDir,
        string $namespace = 'App\\Ui\\Pages',
        ?array $fields = null,
        bool $virtual = false,
        bool $auth = false,
        bool $overwrite = false,
        ?Project $project = null,
        bool $public = false,
    ): array {
        foreach ([$modelOrName, ...array_column($fields ?? [], 'name')] as $name) {
            if (strlen($name) > self::MAX_NAME) { // (it is in the page dozens of times)
                throw new RuntimeException('A name is ' . number_format(strlen($name)) . ' characters long: ' . self::MAX_NAME . ' is the most');
            }
        }
        if (count($fields ?? []) > self::MAX_FIELDS) {
            throw new RuntimeException('A page for ' . number_format(count($fields)) . ' fields: ' . self::MAX_FIELDS . ' is the most');
        }
        [$singular, $plural, $table, $resolvedFields, $secret] = self::introspect($modelOrName, $fields);
        $access = match (true) {
            $public => 'public',
            in_array($table, [Auth::tableName(), 'users'], true) => 'admin',
            default => $auth ? 'user' : 'public',
        };
        $missing = $project !== null && Db::hasConnection() && !in_array($table, Schema::tables(), true);
        $waiting = $missing ? self::migrationOf($table, $project->migrationsDir()) : null;
        if ($waiting !== null && $fields === null && !class_exists($modelOrName)) {
            throw new RuntimeException("{$waiting} makes the table '{$table}': run `lyn migrate` first, so that the page gets its columns (or name them with --fields)");
        }
        // A table called list or match: PHP has no function of that name
        $component = \PhpToken::tokenize("<?php {$plural}")[1]->id === T_STRING ? $plural : "{$plural}Page";
        $slug = self::snake($singular);
        $pluralSlug = self::snake($plural);

        $path = SourceFile::target($pagesDir, $component, $project?->extension() ?? SourceFile::EXTENSIONS[0]);
        if (is_file($path) && !$overwrite) {
            throw new RuntimeException("CRUD page already exists: {$path} (pass --force to overwrite)");
        }

        $code = self::renderCrudSource(
            namespace: trim($namespace, '\\'),
            component: $component,
            singular: $singular,
            plural: $plural,
            slug: $slug,
            pluralSlug: $pluralSlug,
            table: $table,
            fields: $resolvedFields,
            virtual: $virtual,
            access: $access,
            secret: $secret,
        );

        self::write($path, $code, $overwrite, $project);
        $migration = $missing && $waiting === null
            ? AppScaffold::createMigration("create_{$table}_table", $project->migrationsDir(), self::columnsOf($resolvedFields)) : null;
        return [
            'path' => $path,
            'component' => trim($namespace, '\\') . '\\' . $component,
            'table' => $table,
            'fields' => $resolvedFields,
            'access' => $access,
            'migration' => $migration,
            'migrate' => $missing,
        ];
    }

    /** The file in the migrations folder that makes this table, or null. */
    private static function migrationOf(string $table, string $dir): ?string
    {
        foreach (is_dir($dir) ? scandir($dir) ?: [] : [] as $name) {
            if (preg_match('/\.(?:php|sql)\z/', $name) === 1 && preg_match('/create\s*(?:\(|table\s+(?:if\s+not\s+exists\s+)?)\s*[\'"`\[]?'
                . preg_quote($table, '/') . '\b/i', (string) file_get_contents($dir . '/' . $name)) === 1) {
                return $name;
            }
        }
        return null;
    }

    /**
     * @param list<array{name: string, type: string, label: string, required: bool}> $fields
     * @return list<string> the columns of a new table, as a migration writes them
     */
    private static function columnsOf(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (in_array($f['name'], ['created_at', 'updated_at'], true)) {
                continue; // (every table gets them)
            }
            $type = match ($f['type']) {
                'text' => 'text',
                'int', 'integer' => 'integer',
                'float', 'number' => 'float',
                'bool', 'boolean' => 'boolean',
                default => 'string',
            };
            $out[] = "\$t->{$type}(" . var_export($f['name'], true) . ')' . ($f['required'] ? '' : '->nullable()');
        }
        return $out;
    }

    /** Writes the page, unless the project doesn't compile with it or another page has its URL. */
    private static function write(string $path, string $code, bool $overwrite, ?Project $project): void
    {
        $project?->refresh();
        $project?->compileFile($path, $code); // a helper of the same name in another page, say
        $before = $overwrite && is_file($path) ? (string) file_get_contents($path) : null;
        $known = count($project?->routes()->problems() ?? []);
        UiKit::writeNew($path, $code, $overwrite, 'pass --force to overwrite', 'CRUD page');
        if ($project === null) {
            return;
        }
        $project->refresh();
        $problem = $project->routes()->problems()[$known] ?? null;
        if ($problem !== null) {
            $before === null ? unlink($path) : file_put_contents($path, $before);
            $project->refresh();
            throw new RuntimeException("The page would not work here, so it was not kept: {$problem->getMessage()}");
        }
    }

    /** The longest name of a table or column (SQL Server's; the others allow fewer), and the most fields of a page */
    private const MAX_NAME = 128;
    private const MAX_FIELDS = 200;

    /** @var list<string> */
    private const ALLOWED_FIELD_TYPES = ['string', 'text', 'int', 'integer', 'float', 'number', 'bool', 'boolean', 'email'];

    /**
     * Parses `--fields="title:string,price:float,published:bool,notes:text"` into structured field specs.
     *
     * @return list<array{name: string, type: string, label: string, required: bool}>
     */
    public static function parseFields(string $spec): array
    {
        $out = [];
        foreach (explode(',', $spec) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $bits = explode(':', $part);
            $name = preg_replace('/[^A-Za-z0-9_]/', '', trim($bits[0])) ?? '';
            if ($name === '' || $name === 'id') {
                continue;
            }
            $type = strtolower(trim($bits[1] ?? 'string'));
            if (!in_array($type, self::ALLOWED_FIELD_TYPES, true)) {
                throw new RuntimeException("Unknown type '{$type}' for the field {$name}. There are: " . implode(', ', self::ALLOWED_FIELD_TYPES));
            }
            $may = strtolower(trim($bits[2] ?? 'required'));
            if (!in_array($may, ['required', 'nullable'], true) || count($bits) > 3) {
                throw new RuntimeException("The field {$name}: after its type comes nullable, required or nothing, not '" . implode(':', array_slice($bits, 2)) . "'");
            }
            $required = $may !== 'nullable';
            $out[] = [
                'name' => $name,
                'type' => $type,
                'label' => ucwords(str_replace('_', ' ', $name)),
                'required' => $required,
            ];
        }
        return $out;
    }

    /**
     * @param list<array{name: string, type: string, label: string, required: bool}>|null $explicitFields
     * @return array{0: string, 1: string, 2: string, 3: list<array{name: string, type: string, label: string, required: bool}>, 4: array<string, bool>}
     *         what one row and several are called (StudlyCase), the table, its fields, and the columns left out as they hold
     *         secrets or rights (true: a new row needs a value for it)
     */
    private static function introspect(string $modelOrName, ?array $explicitFields): array
    {
        $modelOrName = trim($modelOrName);
        $isModel = class_exists($modelOrName) && is_subclass_of($modelOrName, Model::class);
        $tables = Db::hasConnection() ? Schema::tables() : [];
        if (!$isModel && in_array($modelOrName, $tables, true)) {
            // The name of a table: whatever it is called, singular or plural, that is the one to use
            $table = $modelOrName;
            $plural = self::studly($modelOrName);
            $singular = self::singularize($plural);
        } else {
            $singular = self::studly(substr((string) strrchr('\\' . $modelOrName, '\\'), 1));
            $plural = self::pluralize($singular);
            $table = $isModel ? $modelOrName::tableName() : self::snake($plural);
            if (!$isModel && !in_array($table, $tables, true) && in_array(self::snake($singular), $tables, true)) {
                $table = self::snake($singular); // "Person" with a table person, not persons
            }
        }
        if ($singular === '' || !ctype_alpha($singular[0])) {
            throw new RuntimeException("Invalid model name: '{$modelOrName}'");
        }
        if (!self::usable($table)) {
            throw new RuntimeException("The generator can't write a page for the table '{$table}': its name may only have letters, digits and underscores");
        }

        $columns = in_array($table, $tables, true) ? Schema::columns($table) : null;
        if ($columns !== null && !in_array('id', array_column($columns, 'name'), true)) {
            throw new RuntimeException("The table '{$table}' has no id column, which a CRUD page finds its rows by");
        }
        $fields = $explicitFields ?? [];
        $hidden = [];
        // Columns that hold secrets or decide who may do what aren't taken from a model or table, only from --fields
        $secret = [];
        if ($isModel && $fields === []) {
            $props = (new ReflectionClass($modelOrName))->getDefaultProperties();
            $hidden = is_array($props['hidden'] ?? null) ? $props['hidden'] : [];
            $casts = is_array($props['casts'] ?? null) ? $props['casts'] : [];
            foreach (is_array($props['fillable'] ?? null) ? $props['fillable'] : [] as $col) {
                if (self::keptOff((string) $col)) {
                    $secret[(string) $col] = false;
                } elseif (!in_array($col, $hidden, true)) {
                    $fields[] = self::field((string) $col, (string) ($casts[$col] ?? 'string'), true);
                }
            }
        }
        if ($fields === []) {
            $keys = count(array_filter($columns ?? [], static fn (array $col): bool => $col['pk']));
            foreach ($columns ?? [] as $col) {
                // A column of the key that the database fills in isn't asked for; any other (tenant_id, a code) is, or no
                // row could be added
                $generated = $col['pk'] && ($col['default'] !== null || ($keys === 1 && self::sqlTypeToFieldType($col['type']) === 'int'));
                if (self::keptOff($col['name'])) {
                    $secret[$col['name']] = !$generated && ($col['pk'] || !$col['nullable']) && $col['default'] === null;
                } elseif (!$generated && $col['name'] !== 'id' && self::usable($col['name'])
                    && !in_array($col['name'], ['created_at', 'updated_at', 'deleted_at', ...$hidden], true)) {
                    $fields[] = self::field($col['name'], self::sqlTypeToFieldType($col['type']), $col['pk'] || !$col['nullable']);
                }
            }
        }
        if ($fields === [] && $secret !== []) {
            throw new RuntimeException("The columns of '{$table}' hold secrets or rights by their names (" . implode(', ', array_keys($secret))
                . '): name the ones the page shows with --fields');
        }
        if ($fields === []) {
            $fields = [self::field('name', 'string', true), self::field('status', 'string', false)];
        }
        return [$singular, $plural, $table, $fields, $secret];
    }

    /** @return array{name: string, type: string, label: string, required: bool} */
    private static function field(string $name, string $type, bool $required): array
    {
        return ['name' => $name, 'type' => $type, 'label' => ucwords(str_replace('_', ' ', $name)), 'required' => $required];
    }

    /**
     * Whether a page made from a table leaves this column out: it holds a secret by its name (a password's hash, a token;
     * the names Studio masks by), or decides who may do what (role, is_admin), which a form for everybody mustn't change.
     */
    private static function keptOff(string $column): bool
    {
        return Profiler::isSensitiveKey($column)
            || preg_match('/(?:^|_)(?:salt|otp)(?:_|\z)|^roles?\z|^is_(?:admin|staff|superuser)\z|^admin\z|permissions?\z/i', $column) === 1;
    }

    /** Whether the page's code can name a table or column: its queries take plain names only. */
    private static function usable(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
    }

    private static function studly(string $name): string
    {
        return implode('', array_map(ucfirst(...), preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }

    private static function sqlTypeToFieldType(string $sqlType): string
    {
        $t = strtolower($sqlType);
        if (str_contains($t, 'int')) {
            return 'int';
        }
        if (preg_match('/real|float|double|dec|numeric/', $t) === 1) {
            return 'float';
        }
        if (str_contains($t, 'bool')) {
            return 'bool';
        }
        return 'string';
    }

    private static function singularize(string $word): string
    {
        return match (true) {
            preg_match('/[^aeiou]ies$/i', $word) === 1 => substr($word, 0, -3) . 'y',
            preg_match('/(?:ss|sh|ch|x|z)es$/i', $word) === 1 => substr($word, 0, -2),
            preg_match('/(?:ss|us|is|news|series)$/i', $word) === 1 => $word,
            default => (string) preg_replace('/s$/i', '', $word),
        };
    }

    private static function pluralize(string $word): string
    {
        if (str_ends_with(strtolower($word), 'y') && !preg_match('/[aeiou]y$/i', $word)) {
            return substr($word, 0, -1) . 'ies';
        }
        if (str_ends_with(strtolower($word), 's')) {
            return $word;
        }
        return $word . 's';
    }

    /**
     * @param list<array{name: string, type: string, label: string, required: bool}> $fields
     */
    private static function renderCrudSource(
        string $namespace,
        string $component,
        string $singular,
        string $plural,
        string $slug,
        string $pluralSlug,
        string $table,
        array $fields,
        bool $virtual,
        string $access,
        array $secret,
    ): string {
        $authImport = $access !== 'public' ? "use Lyn\\Auth;\n" : '';
        // On the page and on each of its server functions, which anyone can call without the page
        $authAttr = ['public' => '', 'user' => "#[Auth]\n", 'admin' => "#[Auth('admin')]\n"][$access];
        $colNames = array_map(static fn (array $f): string => $f['name'], $fields);
        $sortableExport = var_export(array_merge(['id'], $colNames), true);

        $rulesLines = [];
        foreach ($fields as $f) {
            $safeType = in_array($f['type'], self::ALLOWED_FIELD_TYPES, true) ? $f['type'] : 'string';
            $r = [];
            $r[] = $f['required'] ? 'required' : 'nullable';
            $r[] = match ($safeType) {
                'int', 'integer' => 'int',
                'float', 'number' => 'numeric',
                'bool', 'boolean' => 'bool',
                'email' => 'email',
                default => 'string',
            };
            $rulesLines[] = '        ' . var_export($f['name'], true) . ' => ' . var_export(implode('|', $r), true) . ',';
        }
        $rulesCode = implode("\n", $rulesLines);

        $columnsPhp = [];
        foreach ($fields as $f) {
            $safeType = in_array($f['type'], self::ALLOWED_FIELD_TYPES, true) ? $f['type'] : 'string';
            $columnsPhp[] = '        ['
                . "'key' => " . var_export($f['name'], true) . ', '
                . "'label' => " . var_export($f['label'], true) . ', '
                . "'type' => " . var_export($safeType, true)
                . '],';
        }
        $columnsCode = implode("\n", $columnsPhp);

        // (a name can hold anything, so only what is safe in a comment is written)
        $names = array_map(static fn (string $n, bool $needed): string => preg_replace('/[^\w ]+/', '_', $n) . ($needed ? " (can't be empty)" : ''), array_keys($secret), $secret);
        $secretNote = $names === [] ? '' : '    // Left out, as they hold secrets or rights: ' . implode(', ', $names) . ".\n"
            . (in_array(true, $secret, true) ? "    // A new row needs a value for what can't be empty: set it in save_{$slug}().\n" : '');
        $select = implode(', ', array_map(static fn (string $c): string => var_export($c, true), array_unique(['id', ...$colNames])));

        $listFn = "list_{$pluralSlug}";
        $saveFn = "save_{$slug}";
        $deleteFn = "delete_{$slug}";
        $exactFn = "exact_{$slug}";

        $bodySection = $virtual
            ? <<<PHP
            <div style="display:flex;padding:8px 14px;border-bottom:1px solid #e2e8f0;background:#f8fafc;font-weight:600;color:#475569;font-size:13px">
                <div style="width:64px">ID</div>
                {array_map(fn (array \$c) => <div key={\$c['key']} style="flex:1">{\$c['label']}</div>, \$columns)}
                <div style="width:130px;text-align:right">Actions</div>
            </div>
            <div
                onScroll={(e) => \$vTop = (int) floor(e.target.scrollTop / 42)}
                style="height:420px;overflow-y:auto;position:relative"
            >
                <div style={'height:' . (count(\$items) * 42) . 'px;position:relative'}>
                    <div style={'transform:translateY(' . (max(0, \$vTop - 5) * 42) . 'px)'}>
                        {array_map(fn (array \$row) => (
                            <div key={\$row['id']} style="height:42px;display:flex;align-items:center;padding:0 14px;border-bottom:1px solid #f1f5f9;font-size:13px">
                                <div style="width:64px;color:#64748b">#{\$row['id']}</div>
                                {array_map(fn (array \$c) => <div key={\$c['key']} style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{(string) (\$row[\$c['key']] ?? '')}</div>, \$columns)}
                                <div style="width:130px;text-align:right">
                                    <button onClick={() => { \$editingId = \$row['id']; \$draft = \$row; \$error = ''; \$showForm = true; }} style="padding:4px 8px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;cursor:pointer;margin-right:4px">Edit</button>
                                    <button onClick={() => { \$error = ''; try { {$deleteFn}(\$row['id']); } catch (\Throwable \$e) { \$error = \$e->getMessage(); } \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, 500); \$items = \$res['items']; \$total = \$res['total']; }} style="padding:4px 8px;border:1px solid #fecdd3;border-radius:5px;background:#fff1f2;color:#be123c;cursor:pointer">Delete</button>
                                </div>
                            </div>
                        ), array_slice(\$items, max(0, \$vTop - 5), 22))}
                    </div>
                </div>
            </div>
PHP
            : <<<PHP
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:13px">
                    <thead>
                        <tr style="background:#f8fafc;border-bottom:1px solid #e2e8f0">
                            <th onClick={() => { \$sortDir = (\$sortBy === 'id' && \$sortDir === 'ASC') ? 'DESC' : 'ASC'; \$sortBy = 'id'; \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = 1; \$lastPage = \$res['lastPage']; }} style="padding:10px 14px;text-align:left;cursor:pointer;color:#475569">ID{\$sortBy === 'id' ? (\$sortDir === 'ASC' ? ' ▲' : ' ▼') : ''}</th>
                            {array_map(fn (array \$c) => (
                                <th key={\$c['key']} onClick={() => { \$sortDir = (\$sortBy === \$c['key'] && \$sortDir === 'ASC') ? 'DESC' : 'ASC'; \$sortBy = \$c['key']; \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = 1; \$lastPage = \$res['lastPage']; }} style="padding:10px 14px;text-align:left;cursor:pointer;color:#475569">{\$c['label']}{\$sortBy === \$c['key'] ? (\$sortDir === 'ASC' ? ' ▲' : ' ▼') : ''}</th>
                            ), \$columns)}
                            <th style="padding:10px 14px;text-align:right;color:#475569">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {count(\$items) === 0
                            ? <tr><td colspan={count(\$columns) + 2} style="padding:24px;text-align:center;color:#64748b">No {$plural} found.</td></tr>
                            : array_map(fn (array \$row) => (
                                <tr key={\$row['id']} style="border-bottom:1px solid #f1f5f9">
                                    <td style="padding:10px 14px;color:#64748b">#{\$row['id']}</td>
                                    {array_map(fn (array \$c) => <td key={\$c['key']} style="padding:10px 14px">{(string) (\$row[\$c['key']] ?? '')}</td>, \$columns)}
                                    <td style="padding:10px 14px;text-align:right;white-space:nowrap">
                                        <button onClick={() => { \$editingId = \$row['id']; \$draft = \$row; \$error = ''; \$showForm = true; }} style="padding:4px 9px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;cursor:pointer;margin-right:6px">Edit</button>
                                        <button onClick={() => { \$error = ''; try { {$deleteFn}(\$row['id']); } catch (\Throwable \$e) { \$error = \$e->getMessage(); } \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$page, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$lastPage = \$res['lastPage']; }} style="padding:4px 9px;border:1px solid #fecdd3;border-radius:5px;background:#fff1f2;color:#be123c;cursor:pointer">Delete</button>
                                    </td>
                                </tr>
                            ), \$items)}
                    </tbody>
                </table>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 16px;border-top:1px solid #e2e8f0;background:#f8fafc;font-size:13px">
                <span style="color:#64748b">{\$total} total</span>
                <div style="display:flex;gap:8px;align-items:center">
                    <button disabled={\$page <= 1} onClick={() => { \$next = max(1, \$page - 1); \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$next, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = \$res['page']; \$lastPage = \$res['lastPage']; }} style="padding:5px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer">Prev</button>
                    <span>Page <strong>{\$page}</strong> / {\$lastPage}</span>
                    <button disabled={\$page >= \$lastPage} onClick={() => { \$next = min(\$lastPage, \$page + 1); \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$next, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = \$res['page']; \$lastPage = \$res['lastPage']; }} style="padding:5px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer">Next</button>
                </div>
            </div>
PHP;

        $initialPerPage = $virtual ? 500 : 15;
        $vTopState = $virtual ? "    \$vTop = state(0);\n" : '';

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

{$authImport}use Lyn\Db\Db;
use Lyn\Page;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;

/** A row for the browser: whole numbers that JavaScript would round (past 2^53) go as text. */
function {$exactFn}(array \$row): array
{
    return array_map(static fn (\$value) => is_int(\$value) && abs(\$value) > 9007199254740991 ? (string) \$value : \$value, \$row);
}

{$authAttr}function {$listFn}(string \$search = '', string \$sortBy = 'id', string \$sortDir = 'DESC', int \$page = 1, int \$perPage = {$initialPerPage}): array
{
    \$allowedSort = {$sortableExport};
    \$col = in_array(\$sortBy, \$allowedSort, true) ? \$sortBy : 'id';
    \$dir = strtoupper(\$sortDir) === 'ASC' ? 'ASC' : 'DESC';

    \$q = Db::table('{$table}')->select({$select}); // only what the page shows goes to the browser
    \$needle = trim(\$search);
    if (\$needle !== '') {
        \$like = '%' . \$needle . '%';
        \$q = \$q->where(static function (\$sub) use (\$like, \$allowedSort) {
            \$first = true;
            foreach (\$allowedSort as \$c) {
                if (\$c === 'id') {
                    continue;
                }
                \$sub = \$first ? \$sub->where(\$c, 'LIKE', \$like) : \$sub->orWhere(\$c, 'LIKE', \$like);
                \$first = false;
            }
            return \$sub;
        });
    }

    \$found = \$q->orderBy(\$col, \$dir)->paginate(\$perPage, \$page);
    \$found['items'] = array_map({$exactFn}(...), \$found['items']);
    return \$found;
}

{$authAttr}#[RateLimit(max: 60, decaySeconds: 60)]
function {$saveFn}(array \$input): array
{
    \$clean = validate(\$input, [
{$rulesCode}
    ]);

    \$id = \$input['id'] ?? null; // a number, or text: a number too long for JavaScript, or a text id
    if (\$id !== null) {
        if (!is_int(\$id) && !is_string(\$id)) {
            throw new RpcError('The id must be a number or text', 422);
        }
        \$changed = Db::table('{$table}')->where('id', \$id)->update(\$clean);
        \$row = Db::table('{$table}')->select({$select})->where('id', \$id)->first();
        // (MySQL counts a row that already held these values as not changed)
        if (\$row === null || (\$changed === 0 && Db::driver() !== 'mysql')) {
            throw new RpcError(\$row === null ? "Not saved: there is no #{\$id} any more" : "Not saved: the database left #{\$id} as it was", 409);
        }
        return {$exactFn}(\$row);
    }

    // (in a transaction, so that nothing else is inserted before the new id is read)
    \$newId = Db::transaction(static fn () => Db::table('{$table}')->insert(\$clean) > 0 ? Db::pdo()->lastInsertId() : null);
    if (\$newId === null) {
        throw new RpcError("Not saved: the database didn't take the new row", 409);
    }
    return {$exactFn}(Db::table('{$table}')->select({$select})->where('id', \$newId)->first() ?? (['id' => (int) \$newId] + \$clean));
}

{$authAttr}#[RateLimit(max: 30, decaySeconds: 60)]
function {$deleteFn}(int|string \$id): bool
{
    if (Db::table('{$table}')->where('id', \$id)->delete() === 0) {
        throw new RpcError("Not deleted: there is no #{\$id} any more, or the database keeps it", 409);
    }
    return true;
}

{$authAttr}function {$component}(): mixed
{
    Page::title('{$plural}');
{$secretNote}    \$columns = [
{$columnsCode}
    ];

    \$initial = {$listFn}('', 'id', 'DESC', 1, {$initialPerPage});
    \$items = state(\$initial['items']);
    \$total = state(\$initial['total']);
    \$page = state(\$initial['page']);
    \$lastPage = state(\$initial['lastPage']);
    \$perPage = state({$initialPerPage});
    \$search = state('');
    \$sortBy = state('id');
    \$sortDir = state('DESC');
    \$showForm = state(false);
    \$editingId = state(null);
    \$draft = state([]);
    \$error = state('');
{$vTopState}
    return (
        <main style="max-width:1040px;margin:32px auto;padding:0 16px;font:14px/1.5 ui-sans-serif,system-ui,sans-serif">
            <section style="border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;background:#fff;color:#0f172a">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #e2e8f0;background:#f8fafc">
                    <h1 style="margin:0;font-size:18px">{$plural}</h1>
                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                        <input
                            type="search"
                            value={\$search}
                            placeholder="Search {$plural}..."
                            onInput={(e) => {
                                \$search = e.target.value;
                                \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, \$perPage);
                                \$items = \$res['items'];
                                \$total = \$res['total'];
                                \$page = \$res['page'];
                                \$lastPage = \$res['lastPage'];
                            }}
                            style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:6px;font:13px inherit;min-width:200px"
                        />
                        <button
                            onClick={() => { \$editingId = null; \$draft = []; \$error = ''; \$showForm = true; }}
                            style="padding:7px 13px;border:none;border-radius:6px;background:#10b981;color:#fff;font-weight:600;cursor:pointer"
                        >+ New {$singular}</button>
                    </div>
                </div>

                {\$error !== '' ? <p style="color:#dc2626;margin:0;padding:8px 16px;font-size:13px">{\$error}</p> : null}
                {\$showForm ? (
                    <div style="padding:14px 16px;border-bottom:1px solid #e2e8f0;background:#f0fdf4">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                            <strong>{\$editingId !== null ? ('Edit {$singular} #' . \$editingId) : 'New {$singular}'}</strong>
                            <button onClick={() => \$showForm = false} style="background:none;border:none;cursor:pointer;color:#64748b">✕</button>
                        </div>
                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:12px">
                            {array_map(fn (array \$c) => (
                                <label key={\$c['key']} style="display:flex;flex-direction:column;gap:4px;font-size:12px;color:#334155">
                                    <span>{\$c['label']}</span>
                                    <input
                                        value={(string) (\$draft[\$c['key']] ?? '')}
                                        onInput={(e) => {
                                            \$next = \$draft;
                                            \$next[\$c['key']] = e.target.value;
                                            \$draft = \$next;
                                        }}
                                        style="padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font:13px inherit;background:#fff"
                                    />
                                </label>
                            ), \$columns)}
                        </div>
                        <div style="display:flex;gap:8px">
                            <button
                                onClick={() => {
                                    try {
                                        \$payload = \$draft;
                                        if (\$editingId !== null) {
                                            \$payload['id'] = \$editingId;
                                        }
                                        {$saveFn}(\$payload);
                                        \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$page, \$perPage);
                                        \$items = \$res['items'];
                                        \$total = \$res['total'];
                                        \$lastPage = \$res['lastPage'];
                                        \$showForm = false;
                                        \$error = '';
                                    } catch (\Throwable \$e) {
                                        \$error = \$e->getMessage();
                                    }
                                }}
                                style="padding:7px 14px;border:none;border-radius:6px;background:#10b981;color:#fff;font-weight:600;cursor:pointer"
                            >Save</button>
                            <button onClick={() => \$showForm = false} style="padding:7px 12px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer">Cancel</button>
                        </div>
                    </div>
                ) : null}

{$bodySection}
            </section>
        </main>
    );
}
PHP;
    }
}

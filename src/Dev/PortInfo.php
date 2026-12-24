<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Compiler\SourceFile;
use Lyn\Config\Env;
use Lyn\Lsp\Server;
use Lyn\Project;
use Lyn\Ui\RemoteRegistry;

/**
 * What Studio's and the Admin Console's pages show that differs between Lyn ports: the framework's name, language
 * and file extension, the sections this port has, and the texts and code samples in its language. The pages
 * themselves (src/Dev/ui/*) are the same files in every port; see docs/studio-api.md.
 *
 * Texts are trusted HTML written here (never user data): the pages put them in as they are.
 */
final class PortInfo
{
    /**
     * Every Studio section of this port (tab.section); the page hides the ones a port leaves out. Not here:
     * activity.workflows and activity.traces, for things lyn-php doesn't have.
     */
    public const STUDIO_FEATURES = [
        'overview.summary', 'overview.env', 'overview.cache',
        'routes.pages', 'routes.endpoints', 'routes.rpc', 'routes.services', 'routes.playground',
        'graph',
        'auth.impersonation', 'auth.matrix', 'auth.global', 'auth.builtin',
        'db.tables', 'db.sql', 'db.migrations', 'db.queue', 'db.connections',
        'activity.live', 'activity.schedules', 'activity.mail',
        'ui.catalog', 'ui.remote', 'ui.crud', 'ui.export', 'ui.install',
        'profiler',
        'diagnostics', 'diagnostics.files',
    ];

    /** Every Admin Console feature; the page hides the tabs of the ones a port leaves out */
    public const ADMIN_FEATURES = ['groups', 'login', 'devLogin', 'rbac', 'rbac.inspect', 'docs', 'csv.import', 'csv.export'];

    /**
     * The sections there are now: in production no mail is kept, so there is no Sent Mail.
     *
     * @return list<string>
     */
    public static function studioFeatures(): array
    {
        return Env::isProduction() ? array_values(array_diff(self::STUDIO_FEATURES, ['activity.mail'])) : self::STUDIO_FEATURES;
    }

    /**
     * @return array{name: string, id: string, lang: string, version: string, fileExt: string, runtime: string,
     *     runtimeVersion: string, componentsRepo: string, keywords: list<string>}
     */
    public static function framework(?Project $project = null): array
    {
        return [
            'name' => 'Lyn PHP',
            'id' => 'lyn-php',
            'lang' => 'php',
            'version' => Server::VERSION,
            'fileExt' => '.' . ($project?->extension() ?? SourceFile::EXTENSIONS[0]),
            'runtime' => 'PHP',
            'runtimeVersion' => PHP_VERSION,
            'componentsRepo' => RemoteRegistry::DEFAULT_REPO,
            'keywords' => ['composer', 'php'],
        ];
    }

    /** @return array<string, string> */
    public static function studioText(): array
    {
        return [
            'envEmpty' => 'No .env variables loaded via Env::load()',
            'cacheEmpty' => 'Nothing is cached. Keep a slow result with <code>Cache::remember(key, seconds, fn)</code>.',
            'servicesEmpty' => <<<'HTML'
                No remote microservices registered. Call <code>Mesh::register('billing', 'http://.../rpc', prefixes: ['Billing\\'])</code> in app/boot.php.
                HTML,
            'rpcPlaceholder' => 'Server function name (e.g. App\Ui\save)',
            'middlewareEmpty' => 'No global middlewares registered via <code>$app->use(...)</code>.',
            'accountsEmpty' => 'No accounts discovered. Connect a DB with a <code>users</code> table or configure <code>Auth::configure(accountsResolver: ...)</code>.',
            'dbNotConnected' => "No database connected. Call <code>Db::connect('sqlite:...')</code> in app/boot.php.",
            'queueEmpty' => "No active or delayed jobs in queue. Dispatch jobs with <code>dispatch('job_name', [...])</code>.",
            'queueProgressEmpty' => 'No tracked progress yet. Call <code>$job->progress($pct, $msg)</code> inside a job handler.',
            'liveEmpty' => <<<'HTML'
                No channels. Pages may follow one after <code>Live::channel('orders', fn (?array $user): bool =&gt; $user !== null)</code> in app/boot.php.
                HTML,
            'liveEventsEmpty' => "No events yet. The app sends one with <code>Live::publish('orders', ['id' =&gt; 1])</code>.",
            'schedulesEmpty' => <<<'HTML'
                No scheduled tasks. Add one with <code>Schedule::call(fn () =&gt; cleanUp(), 'clean-up')-&gt;dailyAt('03:00')</code> in app/boot.php.
                HTML,
            'schedulesNote' => "Due tasks run while <code>lyn schedule:work</code> runs, or when cron calls <code>lyn schedule:run</code> every minute. The dev server doesn't start them.",
            'mailEmpty' => 'No mail yet. Mail sent with <code>Mailer::send($message)</code> shows here; queued mail does once <code>lyn queue:work</code> has sent it.',
            'crudAuthLabel' => 'Protect with <code>#[Auth]</code>',
            'bundlePlaceholder' => '{"schema":"lyn-ui/v1","name":"MyCard","source":"<?php ..."}',
        ];
    }

    /** @return array<string, string> */
    public static function adminText(): array
    {
        return [
            'emptyTitle' => 'Quickstart — Annotate Endpoints &amp; RPCs with #[Admin]',
            'emptyIntro' => 'No admin endpoints or RPCs were discovered yet. Add <code>#[Admin(...)]</code> to any <code>#[Route]</code> endpoint, RPC server function, or plain <code>.lyn</code> function (or create routes under <code>/api/admin/*</code>):',
            'emptyCode' => <<<'PHP'
                <?php
                use Lyn\Admin;
                use Lyn\Auth;
                use Lyn\Http\UploadedFile;
                use Lyn\Route;

                #[Admin(group: 'Users', type: Admin::TABLE, title: 'All Users')]
                #[Route('/api/admin/users')]
                function list_admin_users(string $search = ''): array { ... }

                #[Admin(group: 'Users', type: Admin::IMPORT, title: 'Import Users CSV', columns: ['name', 'email', 'role'])]
                #[Route('/api/admin/users/import', method: 'POST')]
                function import_admin_users(UploadedFile $file, bool $dryRun = false): array { ... }
                PHP,
            'discoveryAttribute' => '#[Admin]',
            'discoveryRegistered' => 'Admin::register()',
            // {name} raw; {nameJson}, {iconJson}, {descriptionJson} as JSON strings; {order}, {nextOrder} numbers;
            // {slug} the group's slug and {slugIdent} the slug with non-alphanumerics as _
            'groupSnippet' => <<<'PHP'
                // app/boot.php — Tab configuration for "{name}"
                Admin::group({nameJson}, icon: {iconJson}, order: {order}, description: {descriptionJson});

                // Add another endpoint or admin-only RPC to this tab:
                #[Admin(group: {nameJson}, type: Admin::TABLE, title: 'New Panel', order: {nextOrder})]
                #[Route('/api/admin/{slug}/example')]
                function example_{slugIdent}(): array { return ['items' => []]; }
                PHP,
            'permissionAttr' => '#[Permission]',
            'rbacDbWarn' => '<strong>Database not connected:</strong> Discovered Permission Objects from <code>.lyn</code> files are shown read-only. Connect a database via <code>Db::connect()</code> to create Roles and User Groups.',
            'rbacNoPermissions' => 'No permission objects match. Add <code>&lt;div permission="key"&gt;</code> or <code>isAllowed(\'key\')</code> in a <code>.lyn</code> component, or define a custom permission object in the Permission Objects tab.',
        ];
    }

    /**
     * The Admin Console's Docs tab: sections of HTML with the tokens docs/studio-api.md lists.
     *
     * @return array{sections: list<array{id: string, label: string, icon: string, keywords: string, html: string}>}
     */
    public static function adminDocs(): array
    {
        $docs = json_decode((string) file_get_contents(__DIR__ . '/../Admin/admin-docs.json'), true);
        return is_array($docs) ? $docs : ['sections' => []];
    }
}

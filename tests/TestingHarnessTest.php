<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Http\UploadedFile;
use Lyn\Live\Live;
use Lyn\Queue\Queue;
use Lyn\Storage\Storage;
use Lyn\Testing\AppTester;

/**
 * Verifies Lyn's built-in `AppTester`, `TestResponse`, and `BrowserSession` harness,
 * including a permanent end-to-end regression suite against the zero-JS ShiftGrid roster app.
 */
final class TestingHarnessTest
{
    public function run(): void
    {
        $tmpData = sys_get_temp_dir() . '/lyn_roster_harness_' . bin2hex(random_bytes(4));
        mkdir($tmpData, 0777, true);
        $prevEnv = getenv('ROSTER_DATA_DIR');
        putenv("ROSTER_DATA_DIR={$tmpData}");

        try {
            Db::reset();
            Auth::reset();
            Live::reset();
            Queue::reset();

            $rosterConfig = dirname(__DIR__) . '/examples/roster/lyn.json';
            $t = AppTester::fromConfig($rosterConfig);

            // 1. SSR + REST assertions via AppTester & TestResponse
            $t->get('/')->assertOk()->assertSee('ShiftGrid');
            $t->get('/requests')->assertOk()->assertSee('Swap');
            $t->get('/staff')->assertOk()->assertSee('Elena Vance');
            $t->get('/analytics')->assertOk()->assertSee('Total Weekly Payroll');
            $t->get('/login')->assertOk()->assertSee('Sign');
            $t->get('/not-a-real-route')->assertNotFound();

            $t->get('/api/health')
                ->assertOk()
                ->assertHeader('Content-Type', 'application/json')
                ->assertJsonPath('ok', true)
                ->assertJsonPath('employees', 12);

            $forecastRes = $t->get('/api/roster/forecast')->assertOk();
            $holidaysRes = $t->get('/api/holidays?year=2026&country=US')->assertOk();

            // 2. RPC + Queue + Live assertions
            $roster = $t->rpc('Roster\\Ui\\Actions\\list_week_roster', [''])->assertRpcOk()->rpcResult();
            $week = (string) $roster['week'];

            $job = $t->rpc('Roster\\Ui\\Actions\\dispatch_payroll_export', [$week])->assertRpcOk()->rpcResult();
            $jobId = (int) $job['jobId'];
            $t->rpc('Roster\\Ui\\Actions\\process_queued_jobs', [5])->assertRpcOk();

            $t->get("/api/payroll/{$jobId}/download")
                ->assertOk()
                ->assertHeader('Content-Type', 'text/csv')
                ->assertSee('Employee,Department,Role');

            // A job belongs to the manager who started it: its page, progress channel and download are theirs
            $manager = Auth::user();
            Assert::same((string) $manager['id'], Queue::ownerOf($jobId), 'the export is dispatched with its owner');
            $t->get("/jobs/{$jobId}")->assertOk()->assertSee("Job #{$jobId}");
            Assert::true(Live::canSubscribe("job:{$jobId}", $manager), 'the owner may follow the job');
            Assert::same($jobId, $t->rpc('Roster\\Ui\\Actions\\process_queued_jobs', [1])->assertRpcOk()->rpcResult()['recent'][0]['jobId'] ?? null);
            $t->actingAs(['id' => 99, 'name' => 'Other Manager', 'role' => 'manager']);
            Assert::same(99, \Lyn\Auth::id(), 'Auth::id() is the id of Auth::user()');
            $t->get("/jobs/{$jobId}")->assertNotFound();
            $t->get("/api/payroll/{$jobId}/download")->assertNotFound();
            Assert::true(!Live::canSubscribe("job:{$jobId}", ['id' => 99]), "another user can't follow it");
            Assert::same([], $t->rpc('Roster\\Ui\\Actions\\process_queued_jobs', [1])->assertRpcOk()->rpcResult()['recent'], "nor see it in the recent jobs");
            $t->guest();

            // Invalid credentials return RPC error
            $t->rpc('Roster\\Ui\\Actions\\sign_in_employee', ['elena@shiftgrid.io', 'badpass'])
                ->assertRpcError('failed');

            // Acting-as role check via AppTester::actingAs()
            $t->actingAs(['id' => 99, 'name' => 'Staff Tester', 'role' => 'staff']);
            $t->rpc('Roster\\Ui\\Actions\\publish_week', [$week])->assertRpcError();
            $t->guest();

            // Realtime Live JSON + SSE stream
            $t->live(['shifts', 'audit_logs'], 0)->assertOk()->assertSee('"events"');
            $t->live(['shifts'], 0, stream: true)
                ->assertOk()
                ->assertHeader('Content-Type', 'text/event-stream');

            // 3. Headless BrowserSession E2E interaction on ShiftGrid
            $node = Os::node();
            if ($node !== '') {
                $snap = $t->browser('/')
                    ->mockFetch('/api/roster/forecast', $forecastRes->body())
                    ->mockFetch('/api/holidays', $holidaysRes->body())
                    ->mockRpc('preview_shift_conflicts', ['hard' => [], 'warnings' => [], 'hours' => 8.0])
                    ->assertSee('understaffed day')
                    ->clickText('Coverage')
                    ->assertUrlContains('view=coverage')
                    ->clickText('ER')
                    ->assertUrlContains('dept=ER')
                    ->assertTitle('ER')
                    ->clickText('ICU')
                    ->assertUrlContains('dept=ICU')
                    ->assertTitle('ICU')
                    ->clickText('DESK')
                    ->assertUrlContains('dept=DESK')
                    ->assertTitle('DESK')
                    ->back()
                    ->assertUrlContains('dept=ICU')
                    ->assertTitle('ICU')
                    ->back()
                    ->assertUrlContains('dept=ER')
                    ->assertTitle('ER')
                    ->type('input[type="search"]', 'Elena')
                    ->assertUrlContains('q=Elena')
                    ->clickText('+ New Shift')
                    ->assertExists('[role="dialog"]')
                    ->assertNoErrors()
                    ->run();

                Assert::contains('dept=ER', $snap['url']);
                Assert::same([], $snap['errors']);
            }
        } finally {
            if ($prevEnv === false) {
                putenv('ROSTER_DATA_DIR');
            } else {
                putenv("ROSTER_DATA_DIR={$prevEnv}");
            }
            Db::reset();
            Auth::reset();
            Live::reset();
            Queue::reset();
            Storage::reset();
            self::rmdir($tmpData);
        }
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir . '/' . $e;
            is_dir($p) ? self::rmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Http\UploadedFile;
use Lyn\Live\Live;
use Lyn\Mail\Mailer;
use Lyn\Queue\Queue;
use Lyn\Schedule\Schedule;
use Lyn\Storage\Storage;
use Lyn\Testing\AppTester;

/**
 * Full end-to-end verification of the zero-JS SprintFlow Project Management & Drag-and-Drop Kanban app.
 */
final class KanbanShowcaseTest
{
    public function run(): void
    {
        $tmpData = sys_get_temp_dir() . '/lyn_kanban_test_' . bin2hex(random_bytes(4));
        mkdir($tmpData, 0777, true);
        $prevEnv = getenv('KANBAN_DATA_DIR');
        putenv("KANBAN_DATA_DIR={$tmpData}");

        try {
            Db::reset();
            Auth::reset();
            Live::reset();
            Queue::reset();
            Storage::reset();
            Mailer::reset();
            Schedule::reset();

            $t = AppTester::fromConfig(dirname(__DIR__) . '/examples/kanban/lyn.json');

            // 1. All SSR pages + 404
            $t->get('/')->assertOk()->assertSee('SprintFlow Core')->assertSee('draggable="true"');
            $t->get('/?project=API')->assertOk()->assertSee('Realtime API &amp; Edge');
            $t->get('/sprints')->assertOk()->assertSee('Sprints &amp; Backlog');
            $t->get('/team')->assertOk()->assertSee('Team Capacity');
            $t->get('/insights')->assertOk()->assertSee('Scheduled Cron Tasks');
            $t->get('/login')->assertOk()->assertSee('demo1234');
            $t->get('/missing-board')->assertNotFound();

            // 2. REST APIs
            $t->get('/api/health')
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('projects', 3)
                ->assertJsonPath('tasks', 26)
                ->assertJsonPath('users', 6);

            $metricsRes = $t->get('/api/projects/metrics?project=SFL')
                ->assertOk()
                ->assertJsonPath('projectCode', 'SFL');

            // 3. Drag-and-drop move (cross-column + intra-column vertical reorder + WIP detection)
            $board = $t->rpc('Kanban\\Ui\\Actions\\load_kanban_board', ['SFL'])->assertRpcOk()->rpcResult();
            $cols = $board['columns'];
            $todoCol = $cols[1];      // Ready
            $inProgCol = $cols[2];    // In Progress (WIP limit 3, has 3 seeded tasks)

            $todoTasks = array_values(array_filter($board['tasks'], static fn (array $tk): bool => $tk['column_id'] === $todoCol['id']));
            $inProgTasks = array_values(array_filter($board['tasks'], static fn (array $tk): bool => $tk['column_id'] === $inProgCol['id']));
            Assert::true(count($todoTasks) >= 2 && count($inProgTasks) >= 2);

            // Drag first Ready task and drop BEFORE first In Progress task (triggers WIP 4/3!)
            $dragTaskId = (int) $todoTasks[0]['id'];
            $firstInProgId = (int) $inProgTasks[0]['id'];
            $moveRes = $t->rpc('Kanban\\Ui\\Actions\\move_kanban_task', [$dragTaskId, (int) $inProgCol['id'], $firstInProgId])
                ->assertRpcOk()
                ->rpcResult();
            Assert::same(true, $moveRes['moved']);
            Assert::same(true, $moveRes['wipExceeded'], 'dropping 4th card into WIP-3 column flags wipExceeded');
            Assert::same(4, $moveRes['columnCount']);

            // Verify exact vertical ordering persisted in SQLite (dragged card is now #1 in In Progress)
            $reordered = Db::table('tasks')->where('column_id', (int) $inProgCol['id'])->orderBy('position', 'asc')->get();
            Assert::same($dragTaskId, (int) $reordered[0]['id'], 'card-over-card drop placed dragged task first');
            Assert::same($firstInProgId, (int) $reordered[1]['id'], 'target card shifted immediately below');

            // 4. Quick-create, Checklist, Comments, Multipart Attachment Upload + Download
            $created = $t->rpc('Kanban\\Ui\\Actions\\quick_create_task', [(int) $board['project']['id'], (int) $todoCol['id'], 'Ship Kanban E2E', (int) $board['activeSprintId']])
                ->assertRpcOk()
                ->rpcResult();
            $newTaskId = (int) $created['id'];
            Assert::contains('SFL-', (string) $created['code']);

            $check = $t->rpc('Kanban\\Ui\\Actions\\add_checklist_item', [$newTaskId, 'Verify drop targets'])->assertRpcOk()->rpcResult();
            Assert::same(1, count($check));
            $toggled = $t->rpc('Kanban\\Ui\\Actions\\toggle_checklist_item', [$newTaskId, 0])->assertRpcOk()->rpcResult();
            Assert::same(true, $toggled[0]['done']);

            $comments = $t->rpc('Kanban\\Ui\\Actions\\add_task_comment', [$newTaskId, 'Looks solid!'])->assertRpcOk()->rpcResult();
            Assert::same('Looks solid!', $comments[0]['body']);

            // Multipart upload via AppTester::upload() + download endpoint
            $upRes = $t->upload("/api/tasks/{$newTaskId}/attachments", [
                'file' => UploadedFile::fake('architecture.md', "# SprintFlow Spec\nZero JS!\n", 'text/markdown'),
            ])->assertCreated();
            $att = $upRes->json();
            Assert::same('architecture.md', $att['file_name'] ?? null);
            $t->get((string) $att['download_url'])
                ->assertOk()
                ->assertSee('# SprintFlow Spec');

            // 5. Durable Queue Auto-Balance + CSV Export + Mailer Digest + Scheduled Cron Tasks
            $bal = $t->rpc('Kanban\\Ui\\Actions\\dispatch_auto_balance', [(int) $board['project']['id']])->assertRpcOk()->rpcResult();
            $exp = $t->rpc('Kanban\\Ui\\Actions\\dispatch_project_export', [(int) $board['project']['id']])->assertRpcOk()->rpcResult();
            $t->rpc('Kanban\\Ui\\Actions\\process_kanban_jobs', [10])->assertRpcOk();

            $balProg = Queue::progress((int) $bal['jobId']);
            Assert::same('completed', $balProg['status'] ?? null);
            Assert::true(($balProg['result']['assigned'] ?? 0) >= 1, 'auto-balancer assigned unassigned tasks');

            $t->get('/api/exports/' . (int) $exp['jobId'] . '/download')
                ->assertOk()
                ->assertHeader('Content-Type', 'text/csv')
                ->assertSee('Code,Title,Column,Sprint');

            // A job belongs to the user who started it: its page, progress channel and download are theirs
            $expId = (int) $exp['jobId'];
            $owner = Auth::user();
            Assert::same((string) $owner['id'], Queue::ownerOf($expId), 'the export is dispatched with its owner');
            $t->get("/jobs/{$expId}")->assertOk();
            Assert::true(Live::canSubscribe("job:{$expId}", $owner));
            $t->actingAs(['id' => 9999, 'name' => 'Someone Else', 'role' => 'admin']);
            $t->get("/jobs/{$expId}")->assertNotFound();
            $t->get("/api/exports/{$expId}/download")->assertNotFound();
            Assert::true(!Live::canSubscribe("job:{$expId}", ['id' => 9999]), "another user can't follow it");
            $insights = $t->rpc('Kanban\\Ui\\Actions\\load_insights', ['SFL'])->assertRpcOk()->rpcResult();
            Assert::same([], $insights['recentJobs'], "nor see it in the recent jobs");
            $t->guest();

            $t->rpc('Kanban\\Ui\\Actions\\send_sprint_digest', ['maya@sprintflow.io'])->assertRpcOk();
            Assert::true(is_file($tmpData . '/mail.log') && str_contains((string) file_get_contents($tmpData . '/mail.log'), 'SprintFlow Workload Digest'));

            $cronRes = $t->rpc('Kanban\\Ui\\Actions\\trigger_scheduled_tasks', [])->assertRpcOk()->rpcResult();
            Assert::true(in_array('overdue-task-audit', $cronRes['ran'] ?? [], true));

            // 6. Realtime live() JSON + SSE
            $t->live(['tasks', 'activities'], 0)->assertOk()->assertSee('"events"');
            $t->live(['tasks'], 0, stream: true)->assertOk()->assertHeader('Content-Type', 'text/event-stream');

            // 7. Headless Browser Hydration + Real HTML5 Drag-and-Drop + Filter Back History!
            $node = Os::node();
            if ($node !== '') {
                $freshBoard = $t->rpc('Kanban\\Ui\\Actions\\load_kanban_board', ['SFL'])->assertRpcOk()->rpcResult();
                $snap = $t->browser('/')
                    ->mockFetch('/api/projects/metrics', $metricsRes->body())
                    ->mockRpc('move_kanban_task', ['moved' => true, 'wipExceeded' => false, 'wipLimit' => 3, 'columnCount' => 3, 'columnName' => 'In Review'])
                    ->mockRpc('load_kanban_board', $freshBoard)
                    ->mockRpc('get_task_detail', $t->rpc('Kanban\\Ui\\Actions\\get_task_detail', [$newTaskId])->rpcResult())
                    // Real HTML5 dragstart -> dragover -> drop -> dragend!
                    ->dragAndDrop("article[data-task-id=\"{$newTaskId}\"]", "div[data-col-id=\"{$cols[3]['id']}\"]")
                    ->assertSee('Updated card in In Review')
                    // Priority filter clicks push history & Back button restores previous filter!
                    ->clickText('Urgent')
                    ->assertUrlContains('priority=urgent')
                    ->assertTitle('URGENT')
                    ->clickText('High')
                    ->assertUrlContains('priority=high')
                    ->assertTitle('HIGH')
                    ->back()
                    ->assertUrlContains('priority=urgent')
                    ->assertTitle('URGENT')
                    // Clicking a card opens the slide-over detail drawer
                    ->clickText('All Priorities')
                    ->click("article[data-task-id=\"{$newTaskId}\"]")
                    ->assertExists('[role="dialog"]')
                    ->assertNoErrors()
                    ->run();

                Assert::same([], $snap['errors']);

                // Hydrate all secondary pages cleanly with 0 errors
                foreach (['/sprints', '/team', '/insights', '/login'] as $pageUri) {
                    $pSnap = $t->browser($pageUri)->assertNoErrors()->run();
                    Assert::same([], $pSnap['errors'], "0 browser errors on {$pageUri}");
                }
            }
        } finally {
            if ($prevEnv === false) {
                putenv('KANBAN_DATA_DIR');
            } else {
                putenv("KANBAN_DATA_DIR={$prevEnv}");
            }
            Db::reset();
            Auth::reset();
            Live::reset();
            Queue::reset();
            Storage::reset();
            Mailer::reset();
            Schedule::reset();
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

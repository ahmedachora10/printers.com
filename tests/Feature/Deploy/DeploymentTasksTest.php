<?php

use App\Actions\System\BackupDatabaseAction;
use App\Models\City;
use App\Models\User;
use App\Support\ComposerBinary;
use App\Support\DeploySeeders;
use App\Support\DeployTasks;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    config()->set('deploy.ui.enabled', true);
    config()->set('deploy.token', 'secret-token');

    $this->superAdmin = User::factory()->create();
    $this->superAdmin->addRole('super-admin');
});

afterEach(function () {
    DeploySeeders::assumeFakerAvailable(null);
    ComposerBinary::forget();
});

it('يُخفي الشاشة ما لم تُرفع راية النشر', function () {
    config()->set('deploy.ui.enabled', false);

    $this->actingAs($this->superAdmin)->get(route('deployment.commands'))->assertNotFound();
    $this->actingAs($this->superAdmin)->post(route('deployment.commands.run'))->assertNotFound();
});

it('يعرض نموذج المفتاح لمن لا إذن له', function () {
    $this->get(route('deployment.commands'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('deployment/unlock'));
});

it('يمنع التنفيذ على من لا إذن له', function () {
    $this->post(route('deployment.commands.run'), ['task' => 'migrate-status'])
        ->assertForbidden()
        ->assertJson(['message' => 'لا إذن لك بتشغيل الأوامر.']);
});

it('يعرض الأوامر مجموعةً مع وصفها', function () {
    $this->actingAs($this->superAdmin)
        ->get(route('deployment.commands'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('deployment/commands')
            ->has('groups')
            ->has('tasks', count(DeployTasks::keys()))
            ->has('seeders')
            ->has('branches')
            ->etc()
        );
});

it('يرفض أمراً خارج القائمة المغلقة', function () {
    $this->actingAs($this->superAdmin)
        ->postJson(route('deployment.commands.run'), ['task' => 'migrate:fresh'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('task');
});

it('يرفض أمراً بلا اسم', function () {
    $this->actingAs($this->superAdmin)
        ->postJson(route('deployment.commands.run'), [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('task');
});

it('يُشغّل أمراً هيّناً ويُدفق مخرجاته', function () {
    $response = $this->actingAs($this->superAdmin)
        ->post(route('deployment.commands.run'), ['task' => 'migrate-status']);

    $response->assertOk();

    expect($response->streamedContent())
        ->toContain('حالة الهجرات')
        ->toContain('== اكتمل النشر ==');
});

it('يعرض مراجعة عمولات المرتجعات المعدَّلة', function () {
    $response = $this->actingAs($this->superAdmin)
        ->post(route('deployment.commands.run'), ['task' => 'redate-refund-commissions']);

    expect($response->streamedContent())
        ->toContain('لا قيود تحتاج تصحيحاً.')
        ->toContain('== اكتمل النشر ==');
});

it('يُسجّل الأمر في سجلّ النشاط باسمه', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('deployment.commands.run'), ['task' => 'optimize-clear'])
        ->streamedContent();

    $this->assertDatabaseHas('activity_log', [
        'log_name' => 'deploy',
        'properties->key' => 'optimize-clear',
        'properties->via' => 'ui',
    ]);
});

it('يأخذ نسخةً احتياطية قبل الهجرات', function () {
    // The test database is in memory, so there is no file to copy; what is meant here is the order,
    // not the backup itself — that it is requested before the schema is touched.
    $this->mock(BackupDatabaseAction::class)
        ->shouldReceive('handle')
        ->once()
        ->andReturn(base_path('storage/app/backups/db-test.sql.gz'));

    $response = $this->actingAs($this->superAdmin)
        ->post(route('deployment.commands.run'), ['task' => 'migrate']);

    expect($response->streamedContent())
        ->toContain('نسخة احتياطية:')
        ->toContain('== اكتمل النشر ==');
});

it('يقف عن الهجرة إن تعذّرت النسخة الاحتياطية', function () {
    // The backup is a safety net, not decoration: its failure means nothing is touched. And the
    // test database is in memory, so the failure here is real, not staged.
    $response = $this->actingAs($this->superAdmin)
        ->post(route('deployment.commands.run'), ['task' => 'migrate']);

    expect($response->streamedContent())
        ->toContain('== فشل النشر ==')
        ->not->toContain('Migrating');
});

it('يشترك مع النشر في القفل نفسه', function () {
    Cache::lock('deploy:running', 60)->get();

    $this->actingAs($this->superAdmin)
        ->post(route('deployment.commands.run'), ['task' => 'migrate-status'])
        ->assertStatus(409);
});

it('يمنع النشر ما دام أمرٌ مفردٌ يعمل', function () {
    Cache::lock('deploy:running', 60)->get();

    $this->actingAs($this->superAdmin)
        ->post(route('deployment.run'), ['dryRun' => true])
        ->assertStatus(409);
});

it('يشترط اختيار زارعٍ واحدٍ على الأقل', function () {
    $this->actingAs($this->superAdmin)
        ->postJson(route('deployment.commands.run'), ['task' => 'seed', 'seeders' => []])
        ->assertStatus(422)
        ->assertJsonValidationErrors('seeders');
});

it('يُشغّل الزارع المختار وحده دون بقية خطوات النشر', function () {
    $this->mock(BackupDatabaseAction::class)
        ->shouldReceive('handle')
        ->andReturn(base_path('storage/app/backups/db-test.sql.gz'));

    $response = $this->actingAs($this->superAdmin)->post(route('deployment.commands.run'), [
        'task' => 'seed',
        'seeders' => ['CitySeeder'],
    ]);

    $response->assertOk();

    expect($response->streamedContent())
        ->toContain('زرع: المدن')
        ->toContain('== اكتمل النشر ==')
        // No code pull, no packages and no maintenance mode — that is the point of the single
        // command.
        ->not->toContain('سحب الكود');

    expect(City::count())->toBeGreaterThan(0);
});

it('يشترط التأكيد قبل زارع البيانات التجريبية', function () {
    $this->actingAs($this->superAdmin)
        ->postJson(route('deployment.commands.run'), [
            'task' => 'seed',
            'seeders' => ['UserSeeder'],
            'demoConfirmed' => false,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('seeders');
});

it('يرفض زارعاً تجريبياً متعذّراً هنا', function () {
    DeploySeeders::assumeFakerAvailable(false);
    ComposerBinary::assume(null);

    $this->actingAs($this->superAdmin)
        ->postJson(route('deployment.commands.run'), [
            'task' => 'seed',
            'seeders' => ['UserSeeder'],
            'demoConfirmed' => true,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('seeders');
});

it('يرفض فرعاً غير موجود', function () {
    $this->actingAs($this->superAdmin)
        ->postJson(route('deployment.commands.run'), [
            'task' => 'loyalty-expire',
            'branch' => 99999,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('branch');
});

it('لا يذكر أمراً واحداً بأمرٍ حرّ في القائمة', function () {
    // The list is closed on purpose: any key in it corresponds to a command written in the code,
    // and only the key is accepted from the request.
    foreach (DeployTasks::all() as $key => $task) {
        expect($task['command'])->not->toContain(' ')
            ->and($key)->toMatch('/^[a-z-]+$/');
    }
});

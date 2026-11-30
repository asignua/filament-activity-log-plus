<?php

declare(strict_types=1);

namespace Asignua\FilamentActivityLogPlus\Tests\Feature;

use Asignua\FilamentActivityLogPlus\Actions\ActivityHistoryAction;
use Asignua\FilamentActivityLogPlus\ActivityLogPlusPlugin;
use Asignua\FilamentActivityLogPlus\Listeners\AuthActivitySubscriber;
use Asignua\FilamentActivityLogPlus\Models\Activity;
use Asignua\FilamentActivityLogPlus\Relations\StringKeyMorphMany;
use Asignua\FilamentActivityLogPlus\Repositories\ActivityRepository;
use Asignua\FilamentActivityLogPlus\Resources\ActivityLog\Pages\ListActivityLog;
use Asignua\FilamentActivityLogPlus\Revert\ActivityReverter;
use Asignua\FilamentActivityLogPlus\Revert\RevertMode;
use Asignua\FilamentActivityLogPlus\Support\Keys;
use Asignua\FilamentActivityLogPlus\Tests\TestCase;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use ReflectionMethod;
use Workbench\App\Models\Article;
use Workbench\App\Models\Document;
use Workbench\App\Models\User;

/**
 * Records and users with UUID keys. The suite runs twice (integer users, and UUID users with
 * FILAMENT_ACTIVITY_LOG_PLUS_TEST_USER_KEY=uuid); `Document` is always UUID-keyed.
 */
class UuidKeysTest extends TestCase
{
    private const array INTEGER_TYPES = ['integer', 'bigint', 'int'];

    public function test_the_morph_ids_are_strings(): void
    {
        $this->assertNotContains(Schema::getColumnType('activity_log', 'subject_id'), self::INTEGER_TYPES);
        $this->assertNotContains(Schema::getColumnType('activity_log', 'causer_id'), self::INTEGER_TYPES);
        $this->assertSame(User::usesUuidKeys(), is_string($this->admin()->getKey()));
    }

    public function test_a_uuid_record_is_logged_with_its_key_and_its_causer(): void
    {
        $user = $this->admin();
        $this->actingAs($user);

        $document = Document::query()->create(['title' => 'Contract']);
        $entry = Activity::query()->where('event', 'created')->latest('id')->firstOrFail();

        $this->assertSame($document->getKey(), $entry->subject_id);
        $this->assertSame($user->getKey(), $entry->causer_id);
        $this->assertTrue($entry->subject?->is($document));
        $this->assertTrue($entry->causer?->is($user));
        $this->assertSame('Contract', $entry->subject_label);
    }

    public function test_an_integer_key_reads_back_as_an_int(): void
    {
        $article = $this->article();
        $entry = Activity::query()->latest('id')->firstOrFail();

        $this->assertSame($article->getKey(), $entry->subject_id);
    }

    public function test_the_history_of_a_uuid_record(): void
    {
        $this->actingAs($this->admin());
        $document = Document::query()->create(['title' => 'Contract']);
        $document->update(['status' => 'signed']);
        Document::query()->create(['title' => 'Other']);

        $history = app(ActivityRepository::class)->forSubject($document->getMorphClass(), $document->getKey(), 50);

        $this->assertSame(['updated', 'created'], $history->pluck('event')->all());

        $html = (string) ActivityHistoryAction::make()->record($document)->getModalContent()?->render();
        $this->assertStringContainsString('signed', $html);
    }

    public function test_a_change_of_a_uuid_record_can_be_reverted(): void
    {
        $this->actingAs($this->admin());
        config(['activity-log-plus.revert.enabled' => true, 'activity-log-plus.revert.require_policy' => false]);
        Gate::define(ActivityLogPlusPlugin::GATE_REVERT, fn (): bool => true);

        $document = Document::query()->create(['title' => 'Draft']);
        $document->update(['title' => 'Final']);
        $document->update(['status' => 'signed']);

        $reverter = app(ActivityReverter::class);
        $entries = $reverter->entriesFor($document, 50);
        $this->assertCount(3, $entries);

        $updated = $entries->first(fn (Activity $entry): bool => ($entry->attribute_changes?->toArray()['attributes']['title'] ?? null) === 'Final');
        $this->assertInstanceOf(Activity::class, $updated);

        $reverter->apply($updated, RevertMode::Revert);

        $this->assertSame('Draft', $document->fresh()?->title);
        $this->assertSame('signed', $document->fresh()?->status);
    }

    public function test_the_user_filter_finds_the_causer_by_its_key(): void
    {
        Gate::define(ActivityLogPlusPlugin::GATE_RESOURCE, fn (): bool => true);
        [$olena, $ivan] = [$this->admin(), $this->admin()];

        $this->actingAs($olena);
        Document::query()->create(['title' => 'By Olena']);
        $this->actingAs($ivan);
        Document::query()->create(['title' => 'By Ivan']);

        $byOlena = Activity::query()->where('subject_label', 'By Olena')->firstOrFail();
        $byIvan = Activity::query()->where('subject_label', 'By Ivan')->firstOrFail();
        $key = $olena->getMorphClass().':'.$olena->getKey();

        $this->assertArrayHasKey($key, app(ActivityRepository::class)->causerLabelsByKey());

        Livewire::test(ListActivityLog::class)
            ->filterTable('causer_id', $key)
            ->assertCanSeeTableRecords([$byOlena])
            ->assertCanNotSeeTableRecords([$byIvan]);
    }

    public function test_the_upgrade_migration_turns_integer_morph_ids_into_strings(): void
    {
        Schema::drop('activity_log');
        Schema::create('activity_log', function ($table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'causer');
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
        (include __DIR__.'/../../database/migrations/add_activity_log_plus_columns.php.stub')->up();
        DB::table('activity_log')->insert(['description' => 'old', 'subject_type' => 'article', 'subject_id' => 42, 'causer_type' => 'user', 'causer_id' => 7]);

        $this->assertContains(Schema::getColumnType('activity_log', 'subject_id'), self::INTEGER_TYPES);

        $migration = include __DIR__.'/../../database/migrations/change_morph_ids_to_string_on_activity_log.php.stub';
        $migration->up();
        $migration->up();

        $this->assertNotContains(Schema::getColumnType('activity_log', 'subject_id'), self::INTEGER_TYPES);
        $this->assertNotContains(Schema::getColumnType('activity_log', 'causer_id'), self::INTEGER_TYPES);
        $this->assertTrue(Schema::hasIndex('activity_log', ['subject_type', 'subject_id']));

        $old = Activity::query()->where('description', 'old')->firstOrFail();
        $this->assertSame(42, $old->subject_id);
        $this->assertSame(7, $old->causer_id);

        $document = Document::query()->create(['title' => 'After the upgrade']);
        $this->assertSame($document->getKey(), Activity::query()->latest('id')->firstOrFail()->subject_id);
    }

    public function test_the_upgrade_migration_has_its_own_publish_tag(): void
    {
        $stubs = array_keys(ServiceProvider::pathsToPublish(null, 'filament-activity-log-plus-uuid-migration'));

        $this->assertCount(1, $stubs);
        $this->assertStringEndsWith('change_morph_ids_to_string_on_activity_log.php.stub', $stubs[0]);
    }

    public function test_role_ids_are_resolved_to_names_with_uuid_and_integer_role_keys(): void
    {
        Schema::create('uuid_roles', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });
        $role = new class extends Model
        {
            use HasUuids;

            protected $table = 'uuid_roles';

            protected $guarded = [];
        };
        $editor = $role::query()->create(['name' => 'editor']);
        config(['permission.models.role' => $role::class]);

        $names = (new ReflectionMethod(AuthActivitySubscriber::class, 'roleNames'))
            ->invoke(app(AuthActivitySubscriber::class), [$editor->getKey(), 'writer']);

        $this->assertSame(['editor', 'writer'], $names);

        // Integer role keys: a whole number is an id (a missing one is dropped), any other string a name.
        config(['permission.models.role' => \Spatie\Permission\Models\Role::class]);
        $admin = \Spatie\Permission\Models\Role::create(['name' => 'admin', 'guard_name' => 'web']);

        $names = (new ReflectionMethod(AuthActivitySubscriber::class, 'roleNames'))
            ->invoke(app(AuthActivitySubscriber::class), [(string) $admin->getKey(), 999, 'reviewer']);

        $this->assertSame(['reviewer', 'admin'], $names);
    }

    public function test_keys(): void
    {
        $this->assertSame(42, Keys::normalize('42'));
        $this->assertSame(42, Keys::normalize(42));
        $this->assertSame('042', Keys::normalize('042'));
        $this->assertSame('01J0ABCDEF', Keys::normalize('01J0ABCDEF'));
        $this->assertSame('99999999999999999999', Keys::normalize('99999999999999999999'));
        $this->assertSame(1_000_000_000_000_000_000, Keys::normalize('1000000000000000000'));
        $this->assertSame(PHP_INT_MAX, Keys::normalize((string) PHP_INT_MAX));
        $this->assertSame('9223372036854775808', Keys::normalize('9223372036854775808'));
        $this->assertSame(0, Keys::normalize('0'));
        $this->assertSame('000123', Keys::normalize('000123'));

        $this->assertSame(1_000_000_000_000_000_000, Keys::forType('int', '1000000000000000000'));
        $this->assertNull(Keys::forType('int', '000123'));
        $this->assertNull(Keys::forType('int', '-1'));
        $this->assertNull(Keys::forType('int', 'abc'));
        $this->assertSame('000123', Keys::forType('string', '000123'));
        $this->assertSame('42', Keys::forType('string', '42'));
        $this->assertSame('42', Keys::forModel(Document::class, 42));
        $this->assertSame(42, Keys::forModel(new Article, '42'));
        $this->assertNull(Keys::normalize(''));
        $this->assertNull(Keys::normalize(null));
        $this->assertNull(Keys::normalize(['x']));
        $this->assertTrue(Keys::same(42, '42'));
        $this->assertFalse(Keys::same(null, null));
        $this->assertSame('42', Keys::column(42));
    }

    public function test_the_activities_of_a_record_bind_its_key_as_a_string_lazy_and_eager(): void
    {
        [$first, $second] = [$this->article(), $this->article('second')];

        $relation = $first->activitiesAsSubject();
        $this->assertInstanceOf(StringKeyMorphMany::class, $relation);
        $this->assertContains((string) $first->getKey(), $relation->getBindings());
        $this->assertNotContains($first->getKey(), $relation->getBindings());

        // Laravel eager-loads integer keys with whereIntegerInRaw(): `"subject_id" in (1, 2)`, which PostgreSQL refuses
        // against the string column. The keys must be bound, as strings.
        DB::enableQueryLog();
        $articles = Article::query()->whereKey([$first->getKey(), $second->getKey()])->with('activitiesAsSubject')->get();
        $eager = collect(DB::getQueryLog())->first(fn (array $query): bool => str_contains($query['query'], 'subject_id'));

        $this->assertNotNull($eager);
        $this->assertStringContainsString('"subject_id" in (?, ?)', $eager['query']);
        $this->assertSame([(string) $first->getKey(), (string) $second->getKey()], array_slice($eager['bindings'], 0, 2));
        $this->assertSame([1, 1], $articles->map(fn (Article $article): int => $article->activitiesAsSubject->count())->all());
        $this->assertSame($first->getKey(), $articles->first()?->activitiesAsSubject->first()?->subject_id);
    }

    public function test_the_activities_of_a_causer_bind_its_key_as_a_string_lazy_and_eager(): void
    {
        [$olena, $ivan] = [$this->admin(), $this->admin()];
        $this->actingAs($olena);
        $this->article();
        $this->actingAs($ivan);
        $this->article('second');

        $relation = $olena->activitiesAsCauser();
        $this->assertInstanceOf(StringKeyMorphMany::class, $relation);
        $this->assertContains((string) $olena->getKey(), $relation->getBindings());

        DB::enableQueryLog();
        $users = User::query()->whereKey([$olena->getKey(), $ivan->getKey()])->with('activitiesAsCauser')->get();
        $eager = collect(DB::getQueryLog())->first(fn (array $query): bool => str_contains($query['query'], 'causer_id'));

        $this->assertNotNull($eager);
        $this->assertStringContainsString('"causer_id" in (?, ?)', $eager['query']);
        $this->assertSame([(string) $olena->getKey(), (string) $ivan->getKey()], array_slice($eager['bindings'], 0, 2));
        $this->assertSame([1, 1], $users->map(fn (User $user): int => $user->activitiesAsCauser->count())->all());
    }

    public function test_the_user_filter_drops_keys_that_cannot_be_in_an_integer_causer_column(): void
    {
        $repository = app(ActivityRepository::class);

        // The string column of 1.4 takes any key.
        $sql = $repository->whereCauserKeys(Activity::query(), ['user:abc', 'user:042']);
        $this->assertSame(['user', 'abc', 'user', '042'], $sql->getBindings());

        // An install made before 1.4 keeps spatie's integer causer_id.
        Schema::drop('activity_log');
        Schema::create('activity_log', function ($table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'causer');
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
        $this->assertContains(Schema::getColumnType('activity_log', 'causer_id'), self::INTEGER_TYPES);

        $sql = $repository->whereCauserKeys(Activity::query(), ['user:abc', 'user:042', 'user:7', 'user:1000000000000000000']);
        $this->assertSame(['user', '7', 'user', '1000000000000000000'], $sql->getBindings());

        $none = $repository->whereCauserKeys(Activity::query(), ['user:abc']);
        $this->assertSame([], $none->getBindings());
        $this->assertStringContainsString('1 = 0', $none->toSql());
    }

    public function test_only_keys_that_fit_the_role_model_reach_where_key(): void
    {
        config(['permission.models.role' => \Spatie\Permission\Models\Role::class]);
        $admin = \Spatie\Permission\Models\Role::create(['name' => 'admin', 'guard_name' => 'web']);

        DB::enableQueryLog();
        $names = (new ReflectionMethod(AuthActivitySubscriber::class, 'roleNames'))
            ->invoke(app(AuthActivitySubscriber::class), [(string) $admin->getKey(), 'reviewer', '042']);
        $bindings = collect(DB::getQueryLog())->pluck('bindings')->flatten()->all();

        $this->assertSame(['reviewer', '042', 'admin'], $names);
        $this->assertNotContains('reviewer', $bindings);
        $this->assertNotContains('042', $bindings);
    }
}

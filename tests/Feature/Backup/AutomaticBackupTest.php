<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Backup\AutomaticBackup;
use App\Backup\DatabaseSnapshot;
use App\Livewire\Household\DatabaseBackup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AutomaticBackupTest extends TestCase
{
    private const SOURCE = 'automatic_backup_source';

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-31 12:00:00');
        $root = sys_get_temp_dir().'/automatic-backup-'.Str::uuid();
        File::makeDirectory($root);
        File::put($root.'/source.sqlite', '');
        $this->folder = $root.'/copies/expense-tracker';
        config([
            'backup.folder' => $this->folder,
            'database.connections.'.self::SOURCE => ['driver' => 'sqlite', 'database' => $root.'/source.sqlite', 'prefix' => ''],
        ]);
        DB::connection(self::SOURCE)->statement('create table payments (id integer primary key)');
        $this->app->bind(DatabaseSnapshot::class, fn (): DatabaseSnapshot => new DatabaseSnapshot(DB::connection(self::SOURCE)));
    }

    protected function tearDown(): void
    {
        DB::purge(self::SOURCE);
        File::deleteDirectory(dirname($this->folder, 2));

        parent::tearDown();
    }

    public function test_it_saves_a_dated_copy_and_creates_the_folder(): void
    {
        $this->assertTrue($this->backup()->run());

        $this->assertSame(['expense-tracker-2026-12-31-120000.sqlite'], $this->files());
        $this->assertStringStartsWith('SQLite format 3', File::get($this->folder.'/'.$this->files()[0]));
        $this->assertSame('2026-12-31 12:00:00', $this->backup()->latest()?->toDateTimeString());
        $this->assertSame([], glob(storage_path(DatabaseSnapshot::WORKING_FOLDER.'/*')) ?: []);
    }

    public function test_only_the_oldest_own_copies_are_deleted(): void
    {
        config(['backup.keep' => 2]);
        File::ensureDirectoryExists($this->folder);
        File::put($this->folder.'/dovolena.sqlite', 'cizí soubor');

        foreach (range(1, 3) as $ignored) {
            $this->backup()->run();
            $this->travel(1)->hours();
        }

        $this->assertSame(['dovolena.sqlite', 'expense-tracker-2026-12-31-130000.sqlite', 'expense-tracker-2026-12-31-140000.sqlite'], $this->files());
    }

    public function test_an_unavailable_folder_is_reported_without_an_exception(): void
    {
        Exceptions::fake();
        File::ensureDirectoryExists(dirname($this->folder));
        File::put($this->folder, 'soubor místo složky');

        $this->assertFalse($this->backup()->run());
        Livewire::test(DatabaseBackup::class)->call('backUp')->assertSee('Záloha se nepovedla');

        Exceptions::assertReportedCount(2);
    }

    public function test_the_settings_card_backs_up_and_shows_the_last_copy(): void
    {
        Livewire::test(DatabaseBackup::class)
            ->assertSee('zatím žádná')
            ->call('backUp')
            ->assertSee('Záloha uložena.')
            ->assertSee('31. 12. 2026 12:00');
    }

    private function backup(): AutomaticBackup
    {
        return app(AutomaticBackup::class);
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_map(fn ($file): string => $file->getFilename(), File::files($this->folder));
    }
}

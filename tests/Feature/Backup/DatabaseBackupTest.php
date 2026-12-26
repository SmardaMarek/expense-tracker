<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Backup\DatabaseSnapshot;
use App\Livewire\Household\DatabaseBackup;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PDO;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'backup_source';

    private string $sourcePath;

    private Connection $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-26 12:00:00');
        $this->sourcePath = (string) tempnam(sys_get_temp_dir(), 'backup-test');
        config(['database.connections.'.self::SOURCE => ['driver' => 'sqlite', 'database' => $this->sourcePath, 'prefix' => '']]);
        $this->source = DB::connection(self::SOURCE);
        $this->source->statement('create table payments (id integer primary key, name text)');
        $this->source->table('payments')->insert([['name' => 'Vymyšlená platba'], ['name' => 'Druhá platba']]);
    }

    protected function tearDown(): void
    {
        DB::purge(self::SOURCE);
        File::delete($this->sourcePath);

        parent::tearDown();
    }

    public function test_the_card_offers_the_download(): void
    {
        Livewire::test(DatabaseBackup::class)
            ->assertSee('Záloha dat')
            ->assertSee('nezašifrovaná')
            ->assertSeeHtml('href="'.route('backup').'"');
    }

    public function test_it_downloads_a_dated_copy_and_deletes_the_temporary_file(): void
    {
        $this->app->bind(DatabaseSnapshot::class, fn (): DatabaseSnapshot => new DatabaseSnapshot($this->source));

        $response = $this->get(route('backup'));

        $response->assertOk();
        $response->assertDownload('expense-tracker-zaloha-2026-12-26.sqlite');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('SQLite format 3', $response->streamedContent());
        $this->assertSame([], $this->temporaryFiles());
    }

    public function test_the_copy_is_complete_and_valid(): void
    {
        $path = (new DatabaseSnapshot($this->source))->create();

        $this->assertSame(['ok', ['Vymyšlená platba', 'Druhá platba']], $this->inspect($path));
    }

    public function test_a_copy_made_during_a_write_holds_only_finished_changes(): void
    {
        $writer = new PDO('sqlite:'.$this->sourcePath);
        $writer->exec('begin immediate');
        $writer->exec("insert into payments (name) values ('Rozepsaná platba')");

        $path = (new DatabaseSnapshot($this->source))->create();
        $writer->exec('rollback');

        $this->assertSame(['ok', ['Vymyšlená platba', 'Druhá platba']], $this->inspect($path));
    }

    public function test_a_failed_copy_leaves_no_file_behind(): void
    {
        $this->source->beginTransaction();

        try {
            (new DatabaseSnapshot($this->source))->create();
            $this->fail('A copy cannot be made inside a transaction.');
        } catch (QueryException) {
            $this->assertSame([], $this->temporaryFiles());
        } finally {
            $this->source->rollBack();
        }
    }

    /**
     * @return array{string, list<string>}
     */
    private function inspect(string $path): array
    {
        $copy = new PDO('sqlite:'.$path);
        $integrity = $copy->query('pragma integrity_check')->fetchColumn();
        $names = $copy->query('select name from payments order by id')->fetchAll(PDO::FETCH_COLUMN);
        unset($copy);
        File::delete($path);

        return [$integrity, $names];
    }

    /**
     * @return list<string>
     */
    private function temporaryFiles(): array
    {
        return glob(storage_path(DatabaseSnapshot::WORKING_FOLDER.'/*')) ?: [];
    }
}

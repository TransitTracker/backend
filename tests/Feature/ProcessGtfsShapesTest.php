<?php

namespace Tests\Feature;

use App\Jobs\StaticData\ProcessGtfsShapes;
use App\Models\Agency;
use App\Models\Gtfs\Shape;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProcessGtfsShapesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        $conn = DB::connection('sqlite');
        $conn->getPdo()->sqliteCreateFunction('ST_GeomFromText', fn ($wkt, $srid) => $wkt);

        Schema::create('shapes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('agency_id');
            $table->string('gtfs_shape_id');
            $table->text('shape');
            $table->float('total_distance')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'gtfs_shape_id']);
        });
    }

    public function test_it_filters_out_shapes_with_fewer_than_two_points(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'gtfs_shapes_');
        file_put_contents($csv, implode("\n", [
            'shape_id,shape_pt_lat,shape_pt_lon,shape_pt_sequence,shape_dist_traveled',
            'valid_shape,45.0,-73.0,0,0',
            'valid_shape,45.1,-73.1,1,100',
            'single_point_shape,46.0,-74.0,0,0',
        ]));

        $agency = new Agency(['id' => 1]);
        $agency->id = 1;

        (new ProcessGtfsShapes($agency, $csv))->handle();

        $this->assertSame(1, Shape::count());
        $this->assertSame('valid_shape', Shape::first()->gtfs_shape_id);

        unlink($csv);
    }

    public function test_it_handles_files_with_only_single_point_shapes_without_error(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'gtfs_shapes_');
        file_put_contents($csv, implode("\n", [
            'shape_id,shape_pt_lat,shape_pt_lon,shape_pt_sequence,shape_dist_traveled',
            'single_point_shape,46.0,-74.0,0,0',
        ]));

        $agency = new Agency(['id' => 1]);
        $agency->id = 1;

        (new ProcessGtfsShapes($agency, $csv))->handle();

        $this->assertSame(0, Shape::count());

        unlink($csv);
    }
}

<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Asignua\FilamentActivityLogPlus\Concerns\LogsActivityPlus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A record with a UUID key: its entries carry a string `subject_id`.
 *
 * @property string $id
 * @property string|null $title
 * @property string|null $status
 */
class Document extends Model
{
    use HasUuids;
    use LogsActivityPlus;

    protected $guarded = [];
}

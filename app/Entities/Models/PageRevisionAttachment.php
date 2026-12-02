<?php

namespace BookStack\Entities\Models;

use BookStack\App\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int    $id
 * @property int    $revision_id
 * @property int    $attachment_id
 * @property string $name
 * @property string $path
 * @property string $extension
 * @property bool   $external
 * @property int    $order
 * @property int    $created_by
 * @property int    $updated_by
 */
class PageRevisionAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'revision_id', 'attachment_id', 'name', 'path',
        'extension', 'external', 'order', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'external' => 'bool',
    ];

    public function revision(): BelongsTo
    {
        return $this->belongsTo(PageRevision::class, 'revision_id');
    }
}

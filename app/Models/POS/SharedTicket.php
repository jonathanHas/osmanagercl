<?php

namespace App\Models\POS;

use Illuminate\Database\Eloquent\Model;

/**
 * A ticket on the till's pinned list. CONTENT is a Java-serialised TicketInfo
 * (see App\Services\Till\SharedTicketEncoder). The till deletes the row when it
 * opens the ticket and writes it back under the same ID if it is pinned again.
 *
 * Written only by App\Services\Till\TillPinService.
 */
class SharedTicket extends Model
{
    protected $connection = 'pos';

    protected $table = 'SHAREDTICKETS';

    protected $primaryKey = 'ID';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['ID', 'NAME', 'CONTENT', 'APPUSER', 'PICKUPID'];
}

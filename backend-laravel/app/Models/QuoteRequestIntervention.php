<?php

namespace App\Models;

use App\Models\Concerns\SoloAggiunta;
use Illuminate\Database\Eloquent\Model;

/**
 * I lavori di una richiesta che ne ha 2 o 3 (una riga per lavoro).
 * Solo aggiunta: le righe non si modificano né si cancellano (vedi Concerns\SoloAggiunta).
 */
class QuoteRequestIntervention extends Model
{
    use SoloAggiunta;

    protected $table = 'quote_request_interventions';

    // chiave composta: Eloquent non la gestisce, ma per la sola aggiunta non serve
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['richiesta_id', 'intervento_id'];
}

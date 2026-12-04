<?php

namespace App\Models\CrmInbox;

use Illuminate\Database\Eloquent\Model;

abstract class CrmInboxModel extends Model
{
    protected $connection = 'landlord';

    /**
     * Usa sqlite en entorno de pruebas en memoria para evitar conexiones aisladas.
     */
    public function getConnectionName(): ?string
    {
        if (config('database.default') === 'sqlite') {
            return 'sqlite';
        }

        return 'landlord';
    }
}

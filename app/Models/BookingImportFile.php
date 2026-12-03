<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingImportFile extends Model
{
    protected $fillable = ['name', 'file_path', 'mime_type', 'content_hash'];
}

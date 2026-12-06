<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

class Admin extends Model
{
    use HasFactory;

    public $table = "admins";

    protected $hidden = ['user_password'];

    public function passwordMatches(string $password): bool
    {
        $stored = (string) $this->user_password;
        return password_get_info($stored)['algo'] !== null
            ? password_verify($password, $stored)
            : hash_equals($stored, $password);
    }

    public function setPassword(string $password): void
    {
        $this->user_password = Hash::make($password);
    }

}

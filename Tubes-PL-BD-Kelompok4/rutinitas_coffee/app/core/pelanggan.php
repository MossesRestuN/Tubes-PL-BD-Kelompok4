<?php
class Pelanggan extends Model
{
    protected string $table = 'pelanggan';
    protected string $pk = 'id_pelanggan';
    protected array $fillable = ['no_hp', 'nama_pelanggan'];
}
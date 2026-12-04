<?php
// Data pelanggan: no_hp dan nama_pelanggan sama sama opsional
class PelangganController extends CrudController
{
    protected string $slug = 'pelanggan';
    protected string $title = 'Pelanggan';
    protected array $writeRoles = ['karyawan', 'manajer', 'owner'];
    protected bool $showId = true;

    protected function model(): Model { return new Pelanggan(); }

    protected function fields(): array
    {
        return [
            'no_hp'          => ['label' => 'No HP', 'type' => 'text', 'rules' => 'max:15|digits|unique:pelanggan,no_hp,id_pelanggan', 'help' => 'Opsional, hanya angka.'],
            'nama_pelanggan' => ['label' => 'Nama Pelanggan', 'type' => 'text', 'rules' => 'max:50', 'help' => 'Opsional.'],
        ];
    }

    // Kolom opsional yang dikosongkan disimpan sebagai NULL, bukan string kosong
    protected function prepare(array $data, ?int $id): array
    {
        foreach ($data as $k => $v) {
            if ($v === '') $data[$k] = null;
        }
        return $data;
    }
}
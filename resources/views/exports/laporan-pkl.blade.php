<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Laporan Rekapitulasi &amp; Penilaian PKL</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #333; line-height: 1.4; }
        .header { text-align: center; border-bottom: 2px solid #0b1c3d; padding-bottom: 10px; margin-bottom: 20px; }
        .header h2, .header h3 { margin: 2px 0; color: #0b1c3d; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #cbd5e1; padding: 8px 10px; text-align: left; }
        th { background-color: #f1f5f9; color: #0b1c3d; font-size: 11px; text-transform: uppercase; }
        .footer { margin-top: 40px; float: right; text-align: center; }
    </style>
</head>
<body>
    <div class="header">
        <h3>PEMERINTAH PROVINSI JAWA BARAT</h3>
        <h3>DINAS PENDIDIKAN - CABANG DINAS WILAYAH II</h3>
        <h2>SMK NEGERI 1 DEPOK</h2>
        <p style="font-size: 10px; margin: 2px 0;">Jl. Raya Tapos, Gg. Bhakti Suci No. 100, Cimpaeun, Tapos, Kota Depok, Jawa Barat 16459</p>
        <p style="font-size: 10px; margin: 2px 0;">Telp: (021) 8790-7233 | Email: smkn1depok@gmail.com | Website: www.smkn1depok.sch.id</p>
        <hr style="border: 1px solid #0b1c3d; margin: 10px 0;">
        <h3 style="margin-top: 10px;">LAPORAN REKAPITULASI ABSENSI &amp; PENILAIAN PKL</h3>
    </div>

    <table>
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Siswa</th>
                <th>Email</th>
                <th>Tempat DUDI / Penempatan</th>
                <th>Kehadiran (%)</th>
                <th>Nilai Akhir DUDI</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $index => $row)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td><b>{{ $row['name'] }}</b></td>
                    <td>{{ $row['email'] }}</td>
                    <td>{{ $row['dudi'] }}</td>
                    <td>{{ $row['kehadiran'] }}</td>
                    <td>{{ $row['nilai'] }}</td>
                    <td>{{ $row['status'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer">
        <p>Depok, {{ date('d F Y') }}</p>
        <p><b>Ketua Pokja PKL / Admin Hubin</b></p>
        <br><br><br>
        <p><b>( _________________________ )</b></p>
    </div>
</body>
</html>

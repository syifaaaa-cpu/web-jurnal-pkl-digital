<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Sertifikat PKL Resmi</title>
    <style>
        @page { size: landscape; margin: 1cm; }
        body { font-family: "Times New Roman", Times, serif; color: #1e293b; background: #ffffff; margin: 0; padding: 0; }
        .certificate-container {
            position: relative;
            width: 100%;
            max-width: 1050px;
            margin: 0 auto;
            padding: 50px 60px;
            border: 12px solid #1e3a8a;
            outline: 4px solid #d97706;
            outline-offset: -18px;
            background: #fdfbf7;
            box-sizing: border-box;
            text-align: center;
        }
        .header-instansi {
            font-size: 14px;
            font-weight: bold;
            letter-spacing: 3px;
            color: #475569;
            text-transform: uppercase;
            margin-bottom: 5px;
        }
        .school-name {
            font-size: 20px;
            font-weight: bold;
            color: #1e3a8a;
            margin-bottom: 25px;
        }
        .certificate-title {
            font-size: 38px;
            font-weight: bold;
            color: #1e3a8a;
            text-transform: uppercase;
            letter-spacing: 4px;
            margin: 10px 0;
        }
        .certificate-subtitle {
            font-size: 14px;
            font-style: italic;
            color: #64748b;
            margin-bottom: 25px;
        }
        .recipient-label {
            font-size: 15px;
            color: #334155;
            margin-bottom: 10px;
        }
        .recipient-name {
            font-size: 32px;
            font-weight: bold;
            color: #b45309;
            font-family: "Georgia", serif;
            margin: 10px 0 20px 0;
            text-decoration: underline;
            text-decoration-color: #d97706;
        }
        .certificate-body {
            font-size: 15px;
            line-height: 1.8;
            color: #334155;
            max-width: 800px;
            margin: 0 auto 40px auto;
        }
        .footer-section {
            width: 100%;
            margin-top: 30px;
        }
        .signature-box {
            width: 35%;
            display: inline-block;
            text-align: center;
            vertical-align: top;
            font-size: 14px;
        }
        .signature-space {
            height: 70px;
        }
        .signer-name {
            font-weight: bold;
            color: #1e3a8a;
            text-decoration: underline;
        }
    </style>
</head>
<body>
    @foreach ($siswas as $siswa)
        <div class="certificate-container">
            <div class="header-instansi">Pemerintah Provinsi Jawa Barat &bull; Dinas Pendidikan</div>
            <div class="school-name">SMK NEGERI 1 DEPOK</div>

            <div class="certificate-title">Sertifikat Penghargaan</div>
            <div class="certificate-subtitle">Nomor: 421.5 / PKL-SMKN1DPK / {{ date('Y') }}</div>

            <div class="recipient-label">Sertifikat ini diberikan dengan bangga kepada:</div>
            <div class="recipient-name">{{ $siswa->name }}</div>

            @php
                $predikatLabel = match ($siswa->grade?->predikat) {
                    'A' => 'SANGAT BAIK (A)',
                    'B' => 'BAIK (B)',
                    'C' => 'CUKUP (C)',
                    'D' => 'KURANG (D)',
                    default => 'BAIK',
                };
            @endphp

            <div class="certificate-body">
                Telah sukses menyelesaikan kegiatan <b>Praktik Kerja Lapangan (PKL)</b> di Industri Mitra
                <b>{{ $siswa->tempat_dudi ?? 'DUDI Mitra SMKN 1 Depok' }}</b>
                mulai dari periode yang telah ditentukan dengan predikat <b>{{ $predikatLabel }}</b>,
                serta menunjukkan dedikasi, kedisiplinan, dan kompetensi keahlian yang tinggi.
            </div>

            <table class="footer-section">
                <tr>
                    <td class="signature-box" style="text-align: left;">
                        <p>Mengetahui,<br>Pembimbing / Pimpinan DUDI</p>
                        <div class="signature-space"></div>
                        <p class="signer-name">( _____________________ )</p>
                    </td>
                    <td style="width: 30%;"></td>
                    <td class="signature-box" style="text-align: right;">
                        <p>Depok, {{ date('d F Y') }}<br>Kepala SMK Negeri 1 Depok</p>
                        <div class="signature-space"></div>
                        <p class="signer-name">Drs. H. Administrator, M.Pd.</p>
                        <p style="font-size: 12px; color: #64748b; margin: 0;">NIP. 19700101 199503 1 001</p>
                    </td>
                </tr>
            </table>
        </div>
        <div style="page-break-after: always;"></div>
    @endforeach
</body>
</html>

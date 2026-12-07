import pathlib
p = pathlib.Path('/usr/local/app/deV2/html/bayarQR/decode.php')
s = p.read_text()
old = """            $map = qris_parse_tlv($payload);
            $merchant = $map['59'] ?? '';
            $stmt = $conn->prepare("INSERT INTO qris_statis (payload, merchant_name) VALUES (?, ?)");
            $stmt->bind_param('ss', $payload, $merchant);
            if ($stmt->execute()) {
                $msg = 'Tersimpan sebagai payload #' . $stmt->insert_id . ' (merchant: ' . htmlspecialchars($merchant) . '). Payload terbaru ini yang dipakai default laman pembayaran (bisa dipilih di sana bila ada lebih dari satu).';
                $msgOk = true;
            } else {
                $msg = 'Gagal menyimpan ke database.';
            }
            $stmt->close();"""
assert old in s and 'c2Err' not in s
new = """            $map = qris_parse_tlv($payload);
            $merchant = $map['59'] ?? '';
            // Guard invarian satu akun (CPA34): kanal harus
            // dikenal + tunggal, dan maksimal satu payload
            // per kanal — ditegakkan di titik simpan.
            $c2Shopee = strpos($payload, 'ID.CO.SHOPEE.WWW') !== false;
            $c2Gopay  = strpos($payload, 'COM.GO-JEK.WWW') !== false;
            $c2Err = '';
            if ($c2Shopee && $c2Gopay) {
                $c2Err = 'kanal ambigu (penanda ShopeePay dan GoPay sekaligus)';
            } elseif (!$c2Shopee && !$c2Gopay) {
                $c2Err = 'kanal tidak dikenal (tanpa penanda merchant yang didukung)';
            } else {
                $c2Marker = $c2Shopee ? 'ID.CO.SHOPEE.WWW' : 'COM.GO-JEK.WWW';
                $c2Ada = $conn->query("SELECT COUNT(*) c FROM qris_statis WHERE payload LIKE '%$c2Marker%'")->fetch_assoc();
                if ((int)$c2Ada['c'] > 0) $c2Err = 'kanal ini sudah memiliki payload (invarian satu akun per kanal) — ganti/hapus yang lama dulu';
            }
            if ($c2Err !== '') {
                $msg = 'Payload ditolak: ' . $c2Err . '.';
            } else {
                $stmt = $conn->prepare("INSERT INTO qris_statis (payload, merchant_name) VALUES (?, ?)");
                $stmt->bind_param('ss', $payload, $merchant);
                if ($stmt->execute()) {
                    $msg = 'Tersimpan sebagai payload #' . $stmt->insert_id . ' (merchant: ' . htmlspecialchars($merchant) . ').';
                    $msgOk = true;
                } else {
                    $msg = 'Gagal menyimpan ke database.';
                }
                $stmt->close();
            }"""
s = s.replace(old, new, 1)
p.write_text(s)
print('decode.php guard terpasang')

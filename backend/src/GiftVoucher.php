<?php
namespace App;

/** Persisted validity for new vouchers; legacy vouchers derive it from their original issue date. */
final class GiftVoucher
{
    public const WIDTH = 1600;
    public const HEIGHT = 1160;
    public static function defaultExpiry(string $issued): string
    {
        $date = new \DateTimeImmutable(substr($issued,0,10),new \DateTimeZone('Asia/Jakarta'));
        return $date->modify('first day of this month')->modify('+6 months')->modify('last day of this month')->format('Y-m-d');
    }

    public static function present(array $voucher): array
    {
        $voucher['expires_on'] = $voucher['expires_on'] ?? self::defaultExpiry($voucher['created_at']);
        return $voucher;
    }

    private static function date(string $date): string
    {
        $months = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        $parts = explode('-',substr($date,0,10));
        return (int)$parts[2].' '.$months[(int)$parts[1]-1].' '.$parts[0];
    }

    private static function escape(string $value): string
    {
        // XML controls are invalid even when escaped. User data is always text, never markup.
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',$value),ENT_QUOTES|ENT_XML1,'UTF-8');
    }

    private static function lines(string $value, int $width): array
    {
        $lines = []; $line = '';
        foreach (preg_split('/\s+/u',trim($value)) as $word) {
            while (mb_strlen($word) > $width) {
                if ($line !== '') { $lines[] = $line; $line = ''; }
                $lines[] = mb_substr($word,0,$width); $word = mb_substr($word,$width);
            }
            if ($line !== '' && mb_strlen($line.' '.$word) > $width) { $lines[] = $line; $line = ''; }
            $line .= ($line === '' ? '' : ' ').$word;
        }
        if ($line !== '') $lines[] = $line;
        return $lines;
    }

    public static function svg(array $voucher, string $branch): string
    {
        $voucher = self::present($voucher);
        $number = number_format($voucher['amount'],0,',','.');
        $amount = 'Rp '.$number;
        $amountSize = min(222,(int)floor(1430/strlen($number)));
        $expiry = self::date($voucher['expires_on']);
        $code = self::escape($voucher['code']);
        $assets = dirname(__DIR__,2).'/frontend/public/';
        $logo = base64_encode(file_get_contents($assets.'voucher-logo-gold.jpg'));
        $background = base64_encode(file_get_contents($assets.'voucher-spa-background.png'));
        $terms = [
            'Voucher tidak dapat diuangkan, berlaku untuk satu kali transaksi dan tidak dapat digabung.',
            'Jika nilai transaksi di bawah nominal yang tertera pada voucher, uang tidak dapat dikembalikan.',
            'Jika nilai transaksi di atas nominal yang tertera pada voucher, perbedaan nominal harus dibayarkan dengan cash/debit.',
            'Kamalaya tidak bertanggung jawab atas voucher yang hilang, dicuri, atau rusak.',
            'Berlaku setiap hari jam 11:00 - 20:00, di Kamalaya Reflexology.',
            'Tidak dapat digabung dengan promo lainnya.',
        ];
        $termsText = ''; $y = 522;
        foreach ($terms as $term) {
            $termsText .= '<circle cx="119" cy="'.($y-9).'" r="4" fill="#FFF"/>';
            foreach (self::lines($term,92) as $line) {
                $termsText .= '<text x="148" y="'.$y.'">'.self::escape($line).'</text>';
                $y += 43;
            }
            $y += 5;
        }
        // Contact details in the supplied reference belong to the Surabaya location.
        $surabaya = (bool)preg_match('/surabaya|jemursari/i',$branch);
        $location = $surabaya ? 'Jl. Raya Jemursari 327' : $branch;
        $locationLines = self::lines($location,32);
        $locationSize = count($locationLines)>2 ? 22 : 29;
        $locationText = '';
        $start = 940-(count($locationLines)-1)*($locationSize+5);
        foreach ($locationLines as $i=>$line) $locationText .= '<text x="1054" y="'.($start+$i*($locationSize+5)).'" font-size="'.$locationSize.'">'.self::escape($line).'</text>';
        $contact = $surabaya ? '0813 2834 1934' : 'Reservasi melalui tim cabang';
        $branchName = self::escape($branch);
        $width = self::WIDTH; $height = self::HEIGHT;
        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}" role="img" aria-labelledby="title description">
  <title id="title">Gift Voucher Kamalaya - {$code}</title>
  <desc id="description">Nilai {$amount}. Berlaku sampai {$expiry}, pukul 23.59 WIB.</desc>
  <defs><clipPath id="logo"><circle cx="220" cy="206" r="154"/></clipPath></defs>
  <image width="{$width}" height="{$height}" preserveAspectRatio="xMidYMid slice" xlink:href="data:image/png;base64,{$background}"/>
  <image x="66" y="52" width="308" height="308" clip-path="url(#logo)" xlink:href="data:image/jpeg;base64,{$logo}"/>
  <g font-family="Impact, 'Arial Narrow', Arial, sans-serif" fill="#FFF" stroke="#81817D" stroke-linejoin="round" paint-order="stroke fill">
    <text x="414" y="264" font-size="141" stroke-width="10">GIFT</text>
    <text x="414" y="350" font-size="74" stroke-width="8">VOUCHER</text>
    <text x="714" y="333" font-size="87" stroke-width="7">Rp.</text>
    <text x="1530" y="339" text-anchor="end" font-size="{$amountSize}" stroke-width="12">{$number}</text>
  </g>
  <rect x="72" y="390" width="1456" height="630" rx="72" fill="#66573C" fill-opacity=".77"/>
  <g font-family="Arial, sans-serif" fill="#FFF">
    <text x="112" y="470" font-size="38" font-weight="bold">Syarat &amp; Ketentuan</text>
    <g font-size="30">{$termsText}</g>
    <rect x="112" y="889" width="820" height="113" rx="16" fill="#FFF"/>
    <text x="144" y="935" font-size="34" font-weight="bold" fill="#111">No Voucher: {$code}</text>
    <text x="144" y="978" font-size="29" font-weight="bold" font-style="italic" fill="#111">Berlaku hingga {$expiry} · 23.59 WIB</text>
    <path d="M1015 908a16 16 0 0 0-16 16c0 12 16 29 16 29s16-17 16-29a16 16 0 0 0-16-16zm0 10a6 6 0 1 1 0 12a6 6 0 0 1 0-12" fill-rule="evenodd"/>
    {$locationText}
    <text x="1054" y="987" font-size="27" font-weight="bold">{$contact}</text>
  </g>
  <text x="1524" y="1095" text-anchor="end" font-family="Arial, sans-serif" font-size="23" fill="#FFF" stroke="#3D2C21" stroke-opacity=".35" stroke-width="3" paint-order="stroke fill">Kamalaya · {$branchName}</text>
  <path d="M0 1138H1600" fill="none" stroke="#FFF" stroke-width="7" stroke-dasharray="8 9"/>
</svg>
SVG;
    }
}

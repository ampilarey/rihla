<?php

namespace Modules\Transport\Support;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Modules\Transport\Http\Controllers\BoatScanRedirect;

/**
 * A passenger's boarding code: a link to the crew's boarding page, so any
 * phone's camera opens it. The token alone opens nothing — the page needs a
 * signed-in crew member. A PNG data URI, which both the tickets page and
 * dompdf draw (follow-ups plan, item 7: moved out of BoatController so the
 * PDF ticket can use it too).
 */
final class TicketQr
{
    public static function png(string $token): string
    {
        return (string) (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => true,
            'eccLevel' => EccLevel::M,
            'scale' => 6,
            'addQuietzone' => true,
            'imageTransparent' => false,
        ])))->render(BoatScanRedirect::urlFor($token));
    }
}

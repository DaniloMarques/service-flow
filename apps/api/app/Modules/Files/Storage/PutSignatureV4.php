<?php

namespace App\Modules\Files\Storage;

use Aws\Signature\S3SignatureV4;

/**
 * The SDK signer leaves content-length and content-type out of a presigned URL (they are on its exclusion lists:
 * the consumer "cannot reproduce them"). For an upload we want the opposite: the engine must refuse a body of
 * another size or type. Removing both names from the lists makes them SignedHeaders of the URL.
 */
final class PutSignatureV4 extends S3SignatureV4
{
    /** @return array<string, bool> */
    protected function getHeaderBlacklist()
    {
        $list = parent::getHeaderBlacklist();
        unset($list['content-length']);

        return $list;
    }

    /** @return array<string, bool> */
    protected function getPresignHeaderDenyList()
    {
        $list = parent::getPresignHeaderDenyList();
        unset($list['content-type']);

        return $list;
    }
}

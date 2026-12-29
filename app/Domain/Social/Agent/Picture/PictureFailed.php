<?php

namespace App\Domain\Social\Agent\Picture;

use RuntimeException;

/** No picture could be made. The message is one plain sentence a person can read. */
final class PictureFailed extends RuntimeException
{
}

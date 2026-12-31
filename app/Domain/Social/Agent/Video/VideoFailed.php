<?php

namespace App\Domain\Social\Agent\Video;

use RuntimeException;

/** The video could not be made. The message is one plain sentence a person can read. */
final class VideoFailed extends RuntimeException
{
}

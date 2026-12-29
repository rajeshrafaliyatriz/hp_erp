<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use RuntimeException;

/** The key was refused (401/403). The chain treats the source as not set up and rests it for a while. */
final class SourceRejected extends RuntimeException
{
}

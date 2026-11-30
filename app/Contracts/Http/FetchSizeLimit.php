<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Http;

/** Which byte limit stopped a TooLarge transfer. */
enum FetchSizeLimit: string
{
    /** The transferred (possibly compressed) bytes or the announced Content-Length passed the wire limit: the decoded size is unknown. */
    case Wire = 'wire';

    /** More decoded body bytes than the decoded limit actually arrived: the decoded size is proven to exceed it. */
    case Decoded = 'decoded';
}

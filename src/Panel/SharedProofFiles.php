<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Validation files of a panel that serves /.well-known/pki-validation/ of EVERY website on the server from one
 * folder (Plesk with its Sectigo extension). A file put there for one owner's website is shown on all the others
 * too, so it may only be put there when it proves nothing for somebody else.
 */
interface SharedProofFiles extends ProofFiles
{
    /**
     * The names among $names that this file, once in place, would also prove although they are websites of
     * another owner on this server. Empty when the file is not served from the shared folder at all.
     *
     * @param string[] $names every name of the order that is proven with this very file
     * @return string[]
     */
    public function strangers(string $fileName, array $names): array;
}

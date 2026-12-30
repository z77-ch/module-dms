<?php

namespace Z77\Module\Dms\Content;

/**
 * A page slug and slot key that name no content area ({@see ContentAreas}): a name that is no folder
 * name, a page or a slot that nobody declared; or a document that cannot be taken over into one
 * ({@see ContentAreas::adopt()}). Nothing was created or changed. The message is a German line — the
 * picker's window shows it, and it tells the developer what to correct.
 */
final class AreaRefused extends \RuntimeException
{
}

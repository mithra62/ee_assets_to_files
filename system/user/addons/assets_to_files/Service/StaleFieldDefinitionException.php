<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Thrown when a field's flip to 'file' is not visible to the model layer, so
 * writing entry values would route through the Assets fieldtype and destroy
 * both the column value and the field's exp_assets_selections rows.
 *
 * Raised before any write happens, so a field that aborts this way is left
 * exactly as it was apart from its (already committed) definition flip.
 */
class StaleFieldDefinitionException extends \RuntimeException
{
}

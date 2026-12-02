<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * What the attachment tools replay of `itop-attachments` is still there (review 2026-11-27, R27-CF-1;
 * doc/itop-branch-notes.md, section 13).
 *
 * Each use is guarded with class_exists() or method_exists() so that a missing module is not a fatal, which also makes a
 * Combodo release that removes or renames one of these turn a check off without a word: a closed ticket's files become
 * removable, and a removal leaves no history line. The matrix installs the newest patch of each branch, so this test is
 * where that release is noticed.
 */
class ItopAttachmentsInternalsTest extends ItopDataTestCaseAlias
{
	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists('AttachmentPlugIn')) {
			$this->markTestSkipped('Needs the itop-attachments module.');
		}
	}

	public function testTheReadOnlyStateQuestionIsStillAsked(): void
	{
		$this->assertTrue(method_exists('AttachmentPlugIn', 'IsReadonlyState'), 'ObjectDelete and ObjectBulkDelete would stop asking whether a host is frozen');
		$this->assertTrue(defined('AttachmentPlugIn::ENUM_GUI_BACKOFFICE'), 'the GUI the console form is asked under');
		$this->assertSame(3, (new \ReflectionMethod('AttachmentPlugIn', 'IsReadonlyState'))->getNumberOfParameters(), 'the signature the tools call it with');
		$this->assertTrue((new \ReflectionMethod('AttachmentPlugIn', 'IsReadonlyState'))->isStatic());
	}

	public function testTheAllowedClassesQuestionIsStillAsked(): void
	{
		$this->assertTrue(method_exists('AttachmentPlugIn', 'IsAttachmentAllowedForObject'), 'core_object_attach would accept a file on a class that shows none');
		$this->assertTrue((new \ReflectionMethod('AttachmentPlugIn', 'IsAttachmentAllowedForObject'))->isStatic());
	}

	public function testTheRemovalEventAndTheHistoryLineStillExist(): void
	{
		$this->assertTrue(defined('EVENT_REMOVE_ATTACHMENT_FROM_OBJECT'), 'an extension that vetoes a removal would not be heard, and the tools would fail on the constant');
		$this->assertTrue(class_exists('CMDBChangeOpAttachmentRemoved'), 'a removal would leave no "attachment removed" line');
		$this->assertTrue(is_subclass_of('CMDBChangeOpAttachmentRemoved', 'CMDBChangeOp'));
		foreach (['filename', 'objclass', 'objkey'] as $sAttCode) {
			$this->assertTrue(\MetaModel::IsValidAttCode('CMDBChangeOpAttachmentRemoved', $sAttCode), $sAttCode);
		}
	}
}

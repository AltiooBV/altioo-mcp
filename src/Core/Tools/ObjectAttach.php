<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Service\Read\NameSuggestion;
use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Read\DocumentAccess;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessGrants;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use AttributeBlob;
use DBObject;
use DBObjectSet;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use ormDocument;
use UserRights;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * Put a file on an object: an attachment, or a blob attribute.
 *
 * Its own tool rather than a `fields` entry on core_object_create, although
 * that route technically works - RestUtils understands `{data, mimetype,
 * filename}` and {@see \Altioo\iTop\Extension\MCP\Service\Write\RestValue} hands it the
 * shape it expects. Two reasons not to leave it there.
 *
 * The first is the ceiling. A base64 payload buried in an open-ended attribute
 * map is invisible to any limit that is not looking for it, so the size check
 * that guards reading would have had no counterpart on the way in.
 *
 * The second is that a file is not an attribute value like the others. The
 * caller has to be told what will happen to a file it cannot see afterwards -
 * which object it lands on, how large it is, what it will be called - and a
 * dry run that says "would set contents" says none of that.
 *
 * What it deliberately does not do is fetch. "Download this URL and attach it"
 * is a request for iTop to make an HTTP call to an address chosen by whatever
 * the model was reading, from inside the network iTop sits in, with iTop's
 * credentials on the wire. The bytes come from the caller or they do not come.
 *
 * @internal
 * @since 1.0.0
 */
class ObjectAttach extends AbstractMCPTool implements PortalAware
{
	/** iTop's own attachment class, from the module that may or may not be installed. */
	private const ATTACHMENT_CLASS = 'Attachment';

	public function getNamespace(): string
	{
		return 'core';
	}

	/** Bytes, which an operator may well want to serve and may well not. */
	public function getToolset(): string
	{
		return 'documents';
	}

	protected function defaultTitle(): string
	{
		return 'Attach Document';
	}

	public function getDescription(): ?string
	{
		if (PortalMode::Current() !== null) {
			return 'Add a file to an object the portal lets this user add attachments to: core_object_get says so with may_attach. '
				.'The content is passed base64-encoded, and must be content you already hold: nothing is downloaded. '
				.'The dry run validates the file and reports where it would land. Files cannot be removed from here.';
		}

		return 'Attach a file to an iTop object, or set one of its document attributes. '
			.'The content is passed base64-encoded, and must be content you already hold: this tool does not download anything. '
			.'Leave att_code out to add an Attachment to the object, the way the console does; give it to set a specific blob attribute, e.g. a picture. '
			.'The dry run validates the file and reports where it would land.';
	}

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Attach a document to an iTop object',
			readOnlyHint: false,
			destructiveHint: false, // additive, except on a blob attribute it replaces
			idempotentHint: false, // calling twice attaches twice
			openWorldHint: false, // nothing outside iTop is contacted
		);
	}

	/**
	 * Withdrawn when nothing here could work.
	 *
	 * Blob attributes exist on stock classes, so the tool is worth offering
	 * without the attachments module; without it, calls that leave att_code out
	 * are refused with the reason rather than silently doing something else.
	 */
	public function isAvailable(): bool
	{
		return true;
	}

	public function getOutputSchema(): ?array
	{
		return WriteOutcome::OutcomeSchema([
			'attached_to' => [
				'type'        => 'object',
				'description' => 'The object the document lands on: its class and id.',
				'additionalProperties' => true,
			],
			'document'    => [
				'type'        => 'object',
				'description' => 'The stored document: filename, mimetype, size in bytes, and the uri that reads it back.',
				'additionalProperties' => true,
			],
			'mimetype_note' => [
				'type'        => ['string', 'null'],
				'description' => 'Why the stored media type is not the one that was declared, or null when it is. The file itself is unchanged either way.',
			],
		]);
	}

	public function getInputSchema(): ?array
	{
		$aSchema = $this->consoleSchema();
		if (PortalMode::Current() !== null) {
			// The portal attaches files as attachments only, and its client reads the
			// descriptions of every tool each time: said once, short.
			unset($aSchema['properties']['att_code']);
			$aSchema['properties']['class']['description'] = 'Class of the object.';
			$aSchema['properties']['id']['description'] = 'Its ID.';
			$aSchema['properties']['filename']['description'] = 'Name the file is stored under, e.g. invoice.pdf.';
			$aSchema['properties']['content_base64']['description'] = 'The file, base64-encoded; content you already hold.';
			$aSchema['properties']['mimetype']['description'] = 'Media type, e.g. application/pdf. Checked against the bytes; left out, it is read off the file.';
		}

		return $aSchema;
	}

	/** @return array<string, mixed> */
	private function consoleSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'class'          => [
					'type'        => 'string',
					'description' => 'iTop class of the object to attach the file to.',
				],
				'id'             => [
					'type'        => 'integer',
					'description' => 'The ID of that object.',
					'minimum'     => 1,
				],
				'filename'       => [
					'type'        => 'string',
					'description' => 'Name the file is stored under, e.g. invoice-2026-03.pdf. A path is reduced to its last element.',
				],
				'content_base64' => [
					'type'        => 'string',
					'description' => 'The file itself, base64-encoded. Content you already hold — nothing is downloaded on your behalf.',
				],
				'mimetype'       => [
					'type'        => 'string',
					'description' => 'Media type of the file, e.g. application/pdf or image/png. Worth naming: an image stored as image/* is one that can be looked at when it is read back. It is checked against the bytes you sent, so a file that turns out to be something else is stored as what it is and the response says so; leave it out and the type is read off the file.',
				],
				'att_code'       => [
					'type'        => 'string',
					'description' => 'Blob attribute to set on the object itself, replacing what it holds. Leave it out to add an Attachment instead, which is what the console\'s Attachments tab does.',
				],
				'simulate'       => DryRun::SimulateSchemaProperty('store the file'),
				'comment'        => ChangeTracking::CommentSchemaProperty('the file is being attached'),
			],
			'required' => ['class', 'id', 'filename', 'content_base64'],
		];
	}

	/**
	 * @param string      $class          The class of the object to attach to
	 * @param int         $id             The ID of that object
	 * @param string      $filename       Name the file is stored under
	 * @param string      $content_base64 The file, base64-encoded
	 * @param string|null $mimetype       Media type, verified against the bytes; read off the file when not given
	 * @param string|null $att_code       Blob attribute to set instead of adding an Attachment
	 * @param bool        $simulate       When true (default), everything is checked and nothing is stored
	 * @param string|null $comment        Why the file is being attached, recorded on the audit row
	 *
	 * @return mixed Where the document landed, and what it is
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When the object, the attribute, the encoding or the size rules the call out.
	 */
	public static function execute(
		string  $class,
		int     $id,
		string  $filename,
		string  $content_base64,
		?string $mimetype = null,
		?string $att_code = null,
		bool    $simulate = DryRun::SIMULATE_BY_DEFAULT,
		?string $comment = null,
	): mixed
	{
		// The advisory scope, before anything reads it: a token pinned to dry
		// runs rehearses whatever the caller passed, and normalising here means
		// every branch and every reported `simulated` below is already right.
		$simulate = DryRun::Simulated($simulate);

		$bPortal = PortalMode::Current() !== null;
		if ($bPortal && $att_code !== null && $att_code !== '') {
			throw ToolRefusal::Because('The portal attaches files as attachments; setting a document attribute is not offered. Leave att_code out.');
		}

		$oTarget = self::target($class, $id);
		[$oDocument, $sMimeTypeNote] = self::document($filename, $content_base64, $mimetype);

		return ($att_code === null || $att_code === '')
			? self::asAttachment($oTarget, $class, $id, $oDocument, $simulate, $comment, $sMimeTypeNote)
			: self::asAttribute($oTarget, $class, $id, $att_code, $oDocument, $simulate, $comment, $sMimeTypeNote);
	}

	/**
	 * The object being attached to, if this caller may modify that one.
	 *
	 * Attaching a file to a ticket is modifying the ticket, whichever of the two
	 * rows the bytes end up in - so the right that is checked is the right to
	 * modify the target, per object, and not the right to create an Attachment
	 * somewhere.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal)
	 */
	private static function target(string $sClass, int $iId): DBObject
	{
		if ($iId < 1) {
			throw ToolRefusal::Because('Invalid ID. Please specify a valid object ID.');
		}
		if (!ExclusionPolicy::Serves($sClass) || !UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($sClass)); // exists, but not for this account to read
		}

		if (ChangeLogReservation::IsReserved($sClass)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($sClass));
		}
		// An attachment is not a host, and its file is not replaced through att_code: that wrote the file of an attachment
		// with no check of the object it belongs to, which a closed ticket's file relies on (ADR 0026, Amendment 1).
		if (AttachmentReservation::IsReserved($sClass)) {
			throw ToolRefusal::Because(AttachmentReservation::Refusal($sClass));
		}
		$sAccessRefusal = AccessGrants::RefusalFor($sClass, $iId);
		if ($sAccessRefusal !== null) {
			throw ToolRefusal::Because($sAccessRefusal);
		}
		if (MetaModel::DBIsReadOnly()) {
			throw ToolRefusal::Because('The database is in read-only mode, cannot attach documents.');
		}

		$oSet = new DBObjectSet(ObjectQuery::ById($sClass, $iId));
		if ($oSet->Count() === 0) {
			throw ToolRefusal::Because("Object {$sClass}::{$iId} not found."); // hide that the object exists
		}
		if (self::portalRefusal(static fn () => ObjectAccess::Current()->Hides($sClass, $iId))) {
			throw ToolRefusal::Because("Object {$sClass}::{$iId} not found."); // out of the portal's reach: the same answer
		}

		// Fetched before the rights check and rewound after, not the other way
		// round: the check is handed this same set, the addon is free to iterate
		// it, and a Fetch() on a spent cursor returns null - which would surface
		// as a fatal on the next line rather than as a refusal. The class comes
		// from the object for the same reason it does everywhere else here:
		// Fetch() instantiates the leaf from a finalclass column already read.
		/** @var DBObject $oObject */
		$oObject = $oSet->Fetch();
		$oSet->Rewind();

		$sFinalClass = get_class($oObject);
		if ($sFinalClass !== $sClass) {
			throw ToolRefusal::Because("Object {$sClass}::{$iId} is of class '{$sFinalClass}'. Rerun with the correct final class.");
		}

		if (!UserRights::IsActionAllowed($sClass, UR_ACTION_MODIFY, $oSet)) {
			throw ToolRefusal::Because("Access denied: cannot modify {$sClass}::{$iId}.");
		}

		if ($oObject->IsReadOnly()) {
			throw ToolRefusal::Because("Object {$sClass}::{$iId} is read-only, cannot attach to it.");
		}

		// The portal's gates, on top of the rights above: its write scope, and
		// the conditions under which its upload field is editable.
		$oAccess = ObjectAccess::Current();
		if (!$oAccess->AttachmentsAreObjects()) {
			$sRefusal = $oAccess->RefusalToAttach($oObject);
			if ($sRefusal !== null) {
				throw ToolRefusal::Because($sRefusal);
			}
		}

		return $oObject;
	}

	/**
	 * The one extra key a response carries when the stored media type is not
	 * the one that was asked for.
	 *
	 * Present only when there is something to say, so a caller that declared
	 * nothing surprising sees the same response shape it always did. The dry
	 * run reports it too, which is the point of a dry run: the answer to "what
	 * would this store" has to include the label.
	 *
	 * @return array{mimetype_note?: string}
	 */
	private static function mimeTypeNote(?string $sNote): array
	{
		// Always the key, null when there is nothing to say. A field that
		// appears only sometimes is a second response shape.
		return ['mimetype_note' => $sNote];
	}

	/**
	 * The file, decoded and bounded.
	 *
	 * The same ceiling as reading, applied to the decoded bytes rather than to
	 * the base64: what matters is what lands in the database, and a caller told
	 * the limit in the units it sent would still have to do the arithmetic.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal)
	 * @return array{0: ormDocument, 1: string|null} The file, and what to tell
	 *                                                the caller when the type
	 *                                                it declared was not used.
	 */
	private static function document(string $sFilename, string $sBase64, ?string $sMimeType): array
	{
		// basename() and not a rejection: a client that sends a path is a
		// client that had one, not an attack, and the last element is what it
		// meant. What must not survive is anything a later reader might treat
		// as a path.
		$sFilename = trim(basename(str_replace('\\', '/', $sFilename)));
		if ($sFilename === '' || $sFilename === '.' || $sFilename === '..') {
			throw ToolRefusal::Because('A filename is required.');
		}

		$sData = base64_decode($sBase64, true);
		if ($sData === false) {
			throw ToolRefusal::Because('content_base64 is not valid base64. Send the file base64-encoded, with no data: prefix and no line breaks.');
		}
		if ($sData === '') {
			throw ToolRefusal::Because('The file is empty.');
		}

		$iMax = DocumentAccess::MaxBytes();
		if (strlen($sData) > $iMax) {
			if (PortalMode::Current() !== null) {
				// An operator's setting is not an end user's vocabulary (review 2026-11-18, RT-13): the log keeps it.
				ErrorReport::Log(sprintf('Refused a %d byte file for a portal user: %s allows %d.', strlen($sData), DocumentAccess::MODULE_SETTING_MAX_BYTES, $iMax));
				throw ToolRefusal::Because(sprintf('The file is %s, which is more than this connection accepts. Add a smaller one.', DocumentAccess::HumanBytes(strlen($sData))));
			}

			throw ToolRefusal::Because(sprintf(
				'The file is %d bytes and this instance accepts at most %d through MCP (%s).',
				strlen($sData),
				$iMax,
				DocumentAccess::MODULE_SETTING_MAX_BYTES
			));
		}

		// The declared type is a claim about bytes this endpoint is holding, so
		// it is checked against them rather than stored on trust. See
		// DocumentAccess::VerifiedMimeType() for why a disagreement overrides
		// rather than refuses.
		[$sVerified, $sNote] = DocumentAccess::VerifiedMimeType($sData, $sMimeType);

		return [new ormDocument($sData, $sVerified, $sFilename), $sNote];
	}

	/**
	 * The console's answer: a row in Attachment pointing at the object.
	 *
	 * SetItem() is iTop's own, and does more than fill two columns - it carries
	 * the organisation across, which is what the attachment's own visibility
	 * rules are read from. temp_id is emptied because a temporary attachment is
	 * one still tied to a form that has not been submitted; this one is already
	 * attached to a saved object.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal)
	 */
	private static function asAttachment(DBObject $oTarget, string $sClass, int $iId, ormDocument $oDocument, bool $bSimulate, ?string $sComment, ?string $sMimeTypeNote = null): mixed
	{
		if (!MetaModel::IsValidClass(self::ATTACHMENT_CLASS)) {
			throw ToolRefusal::Because(
				'This iTop has no Attachment class, so a file can only be stored in a document attribute. '
				.'Call core_class_schema on the class and pass att_code, or install the attachments module.'
			);
		}
		// iTop shows attachments only on the classes the module lists in `allowed_classes` (Ticket by default),
		// and an Attachment on any other class would sit where no console user can see or remove it (review
		// 2026-11-23, B9). The portal's own gate asks the same (PortalForms::ShowsAttachments()). Absent before
		// iTop 3.2.1, where there is nothing to ask.
		if (class_exists('AttachmentPlugIn') && method_exists('AttachmentPlugIn', 'IsAttachmentAllowedForObject') && !\AttachmentPlugIn::IsAttachmentAllowedForObject($oTarget)) {
			throw ToolRefusal::Because("Attachments are not enabled on class '{$sClass}' in this iTop, so a file attached to {$sClass}::{$iId} would not be shown to anyone. Attach it to an object of a class that has attachments (a ticket, by default).");
		}
		// The console's form takes no file on an object the attachments module freezes (closed tickets by default), and
		// core_object_delete would not remove it again (doc/adr/0026, Amendment 5). The portal asks its own in target().
		if (ObjectAccess::Current()->AttachmentsAreObjects() && class_exists('AttachmentPlugIn')) {
			if (!method_exists('AttachmentPlugIn', 'IsReadonlyState')) {
				throw ToolRefusal::Because('Attachments cannot be added here: this iTop\'s attachments module no longer offers the check that freezes the files of a closed object, which this endpoint asks before adding one. Add it in the console, or update this extension.');
			}
			if (\AttachmentPlugIn::IsReadonlyState($oTarget, $oTarget->GetState(), \AttachmentPlugIn::ENUM_GUI_BACKOFFICE)) {
				throw ToolRefusal::Because("The attachments of {$sClass}::{$iId} are read-only in its current state, so no file can be added to it.");
			}
		}
		// The portal inserts the row itself and asks no right on the class,
		// which the stock profile does not hold (doc/adr/0011): what gates it
		// is the host object and the form, checked in target().
		$bPortal = !ObjectAccess::Current()->AttachmentsAreObjects();
		if (!$bPortal && !UserRights::IsActionAllowed(self::ATTACHMENT_CLASS, UR_ACTION_CREATE)) {
			throw ToolRefusal::Because('Access denied: cannot create attachments.');
		}

		$oAttachment = MetaModel::NewObject(self::ATTACHMENT_CLASS);
		$oAttachment->SetItem($oTarget);
		$oAttachment->Set('temp_id', '');
		$oAttachment->Set('contents', $oDocument);

		DryRun::Check($oAttachment, "An attachment on {$sClass}::{$iId}");

		if ($bSimulate) {
			// A rehearsal's reason is on its audit row as a write's is: the row is what lists it (R29-5).
			ChangeTracking::ExplainRehearsal($sComment);
			return ToolOutput::StructuredWrite(['class' => self::ATTACHMENT_CLASS]
				+ WriteOutcome::Identity(self::ATTACHMENT_CLASS, null)
				+ [
					'simulated'   => true,
					'valid'       => true,
					'attached_to' => ['class' => $sClass, 'id' => $iId],
					'document'    => DocumentAccess::Describe($oDocument, self::ATTACHMENT_CLASS, 0, 'contents'),
				]
				+ self::mimeTypeNote($sMimeTypeNote));
		}

		// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
		// tool's own source, once the call is known to commit and before it writes.
		$sCapRefusal = WriteCap::RefusalFor(1);
		if ($sCapRefusal !== null) {
			throw ToolRefusal::Because($sCapRefusal);
		}

		ChangeTracking::Explain($sComment);

		// The answer is built inside the catch, not after it.
		//
		// DBInsert() commits and then returns, so everything below it runs with
		// the row already written - and a failure there is not a failed write,
		// it is a write nobody described. Left outside, a TypeError in the
		// description reached the SDK as an unhandled error: the caller was
		// told "Error while executing tool", with no reference and no id, for
		// an attachment that was sitting in the database. The reasonable next
		// move on that answer is to attach the file again.
		try {
			$iAttachmentId = $oAttachment->DBInsert();
			self::leaveHistoryTrace($oTarget, $oAttachment);

			return ToolOutput::StructuredWrite(['class' => self::ATTACHMENT_CLASS]
				+ WriteOutcome::Identity(self::ATTACHMENT_CLASS, $iAttachmentId)
				+ [
					'simulated'   => false,
					'valid'       => true,
					'attached_to' => ['class' => $sClass, 'id' => $iId],
					'document'    => DocumentAccess::Describe($oDocument, self::ATTACHMENT_CLASS, $iAttachmentId, 'contents'),
				]
				+ self::mimeTypeNote($sMimeTypeNote));
		} catch (\Throwable $e) {
			// Committed or not, asked the same way core_object_create asks: an
			// unsaved object carries a negative temporary key, so a positive
			// one means the row reached the database.
			$iCommittedId = WriteOutcome::CommittedId($oAttachment);
			if ($iCommittedId === null) {
				throw ToolRefusal::Because(ErrorReport::OpaqueFailure('Failed to attach the document', $e));
			}

			// Stored, and the description of it is what failed. Reported as the
			// success it is, with the failure attached rather than substituted
			// for it - the file is not attached twice because the answer was
			// hard to build.
			return ToolOutput::StructuredWrite(['class' => self::ATTACHMENT_CLASS]
				+ WriteOutcome::Identity(self::ATTACHMENT_CLASS, $iCommittedId)
				+ [
					'simulated'   => false,
					'valid'       => true,
					'attached_to' => ['class' => $sClass, 'id' => $iId],
					'document'    => ['filename' => $oDocument->GetFileName(), 'mimetype' => $oDocument->GetMimeType()],
					'warning'     => ErrorReport::OpaqueFailure(
						"The document was attached as {$iCommittedId}, but the call failed while describing it",
						$e
					),
				]
				+ self::mimeTypeNote($sMimeTypeNote));
		} finally {
			// For the audit row: an attachment, once stored, counts as the object it was added to (ADR 0019).
			if (WriteOutcome::CommittedId($oAttachment) !== null) {
				WriteSummary::Note($sClass, $iId, WriteSummary::ATTACHED);
			}
		}
	}

	/**
	 * What iTop leaves when a file is added, in either mode: the history line
	 * and the event the attachment module raises.
	 *
	 * The console's own upload does the same in AttachmentPlugIn::UpdateAttachments()
	 * (itop-attachments/main.itop-attachments.php:303-377): a
	 * CMDBChangeOpAttachmentAdded (GetActionChangeOp(), :576-583, recorded by
	 * RecordHistory(), :561-569) and EVENT_ADD_ATTACHMENT_TO_OBJECT (:361). The
	 * portal does it in ObjectFormManager::FinalizeAttachments. This is the same
	 * row and the same event, so the console shows the file in the object's
	 * history whoever attached it. The line is written once the file is
	 * attached, never for a dry run, and CMDBChange.userinfo stays iTop's own
	 * (doc/adr/0009).
	 */
	private static function leaveHistoryTrace(DBObject $oTarget, DBObject $oAttachment): void
	{
		$oDocument = $oAttachment->Get('contents');
		$oChangeOp = new \CMDBChangeOpAttachmentAdded();
		$oChangeOp->Set('attachment_id', $oAttachment->GetKey());
		$oChangeOp->Set('filename', $oDocument instanceof ormDocument ? $oDocument->GetFileName() : '');
		$oChangeOp->Set('objclass', get_class($oTarget));
		$oChangeOp->Set('objkey', $oTarget->GetKey());
		$oChangeOp->DBInsertNoReload();

		$aData = ['attachment' => $oAttachment];
		$oTarget->FireEvent(EVENT_ADD_ATTACHMENT_TO_OBJECT, $aData);
	}

	/**
	 * The other answer: the file is the value of an attribute on the object.
	 *
	 * This one replaces what was there, which is why the dry run reports the
	 * document that would go in: a picture set on the wrong object is not
	 * recoverable from the response that says it worked.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal)
	 */
	private static function asAttribute(DBObject $oTarget, string $sClass, int $iId, string $sAttCode, ormDocument $oDocument, bool $bSimulate, ?string $sComment, ?string $sMimeTypeNote = null): mixed
	{
		if (!MetaModel::IsValidAttCode($sClass, $sAttCode) || ExclusionPolicy::ExcludesAttribute($sClass, $sAttCode)) {
			throw ToolRefusal::Because("Unknown attribute '{$sAttCode}' on class '{$sClass}'.".NameSuggestion::ForAttribute($sClass, $sAttCode));
		}

		$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
		if (!$oAttDef instanceof AttributeBlob) {
			throw ToolRefusal::Because("Attribute '{$sAttCode}' on '{$sClass}' does not hold a document. Use core_object_update for it.");
		}
		if (!$oAttDef->IsWritable()) {
			throw ToolRefusal::Because("Attribute '{$sAttCode}' is not writable.");
		}
		// With the object in hand, UR_ALLOWED_DEPENDS is resolved and anything
		// short of a yes is a no. Read as a boolean, DEPENDS is 2 and therefore
		// truthy, which turns "ask me again with the object" into "yes".
		$oInstanceSet = new DBObjectSet(ObjectQuery::ById($sClass, $iId));
		if (UserRights::IsActionAllowedOnAttribute($sClass, $sAttCode, UR_ACTION_MODIFY, $oInstanceSet) !== UR_ALLOWED_YES) {
			throw ToolRefusal::Because("Write access denied on attribute '{$sAttCode}'.");
		}

		$oTarget->Set($sAttCode, $oDocument);

		DryRun::Check($oTarget, "{$sClass}::{$iId}");

		if ($bSimulate) {
			// A rehearsal's reason is on its audit row as a write's is: the row is what lists it (R29-5).
			ChangeTracking::ExplainRehearsal($sComment);
			return ToolOutput::StructuredWrite(['class' => $sClass]
				+ WriteOutcome::Identity($sClass, $iId)
				+ [
					'simulated'   => true,
					'valid'       => true,
					'attached_to' => ['class' => $sClass, 'id' => $iId],
					'document'    => DocumentAccess::Describe($oDocument, $sClass, $iId, $sAttCode),
				]
				+ self::mimeTypeNote($sMimeTypeNote));
		}

		// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
		// tool's own source, once the call is known to commit and before it writes.
		$sCapRefusal = WriteCap::RefusalFor(1);
		if ($sCapRefusal !== null) {
			throw ToolRefusal::Because($sCapRefusal);
		}

		ChangeTracking::Explain($sComment);

		// Inside the catch for the same reason as the attachment branch: this
		// one updates an object that already exists, so "did it write" cannot
		// be answered from a key - but a failure while describing the write is
		// still not a failed write, and answering as though it were sends the
		// caller to store the file a second time.
		// What is about to be written, for the audit row, whether or not iTop keeps a history of it (ADR 0019).
		$aPending = array_keys($oTarget->ListChanges());

		try {
			$oTarget->DBUpdate();

			return ToolOutput::StructuredWrite(['class' => $sClass]
				+ WriteOutcome::Identity($sClass, $iId)
				+ [
					'simulated'   => false,
					'valid'       => true,
					'attached_to' => ['class' => $sClass, 'id' => $iId],
					'document'    => DocumentAccess::Describe($oDocument, $sClass, $iId, $sAttCode),
				]
				+ self::mimeTypeNote($sMimeTypeNote));
		} catch (\Throwable $e) {
			throw ToolRefusal::Because(ErrorReport::OpaqueFailure('Failed to store the document', $e));
		} finally {
			// iTop clears the pending values once the row is written, so a failure after that is still said.
			if ($oTarget->ListChanges() === []) {
				WriteSummary::NoteUpdate($sClass, $iId, $aPending);
			}
		}
	}
}

<?php
/* Copyright (C) 2026 Krisztian Vanyolai
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       fieldservice/class/actions_fieldservice.class.php
 * \ingroup    fieldservice
 * \brief      Field Service hooks for Intervention UI.
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';
require_once __DIR__.'/fieldserviceworkorderstate.class.php';

/**
 * Field Service hook actions.
 */
class ActionsFieldService extends CommonHookActions
{
	private const ACTION_BILLED = 'setfieldservicebilled';
	private const ACTION_UNBILLED = 'setfieldserviceunbilled';

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $resprints = '';

	/** @var bool|null Cached core billed-field capability */
	private $coreHasBilledField = null;

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Take back the manual billing classification of a work order.
	 *
	 * Classifying as billed happens on invoice.php, where the invoices are linked.
	 * The core Fichinter status is left alone. The action name differs from the
	 * core "classifyunbilled". Linked invoices stay linked.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Intervention
	 * @param string|null $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int<-1,0>
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if (($parameters['currentcontext'] ?? '') !== 'interventioncard' || empty($object->id)) {
			return 0;
		}
		if ($action !== self::ACTION_UNBILLED) {
			return 0;
		}

		$action = '';
		$langs->load('fieldservice@fieldservice');

		if (!$this->canClassifyBilling($user)) {
			$this->errors[] = $langs->trans('NotEnoughPermissions');
			return -1;
		}

		$state = new FieldServiceWorkOrderState($this->db);
		if ($state->fetchByIntervention((int) $object->id) < 0) {
			$this->errors[] = $state->error;
			return -1;
		}

		// The page may be stale: only run the action that is offered right now.
		if ($this->getBillingAction($object, $this->getEffectiveBillingStatus($object, $state)) !== self::ACTION_UNBILLED) {
			$this->errors[] = $langs->trans('FieldServiceBillingChangeNotAllowed');
			return -1;
		}

		$targetStatus = (int) $object->status === Fichinter::STATUS_CLOSED
			? FieldServiceWorkOrderState::BILLING_PENDING
			: FieldServiceWorkOrderState::BILLING_OPEN;

		$this->db->begin();
		$result = $state->ensureForIntervention((int) $object->id, $user);
		if ($result > 0) {
			$result = $state->setBillingStatus($targetStatus, $user);
		}
		if ($result < 0) {
			$this->db->rollback();
			$this->errors = array_merge($this->errors, array_filter(array_merge(array($state->error), $state->errors)));
			return -1;
		}
		$this->db->commit();

		header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $object->id));
		exit;
	}

	/**
	 * Show the manual billing buttons on the Intervention card.
	 *
	 * The core card ignores the returned resprints here, so this hook prints.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Intervention
	 * @param string|null $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		$this->resprints = '';
		if (($parameters['currentcontext'] ?? '') !== 'interventioncard' || empty($object->id)) {
			return 0;
		}

		$langs->load('fieldservice@fieldservice');

		$state = new FieldServiceWorkOrderState($this->db);
		$state->fetchByIntervention((int) $object->id);
		$billingStatus = $this->getEffectiveBillingStatus($object, $state);

		$billingAction = $this->getBillingAction($object, $billingStatus);
		if ($billingAction !== '' && $this->canClassifyBilling($user) && !in_array($action, array('presend', 'editdescription'), true)) {
			$invoiceUrl = dol_buildpath('/fieldservice/invoice.php', 1).'?id='.((int) $object->id);
			if ($billingAction === self::ACTION_BILLED) {
				print dolGetButtonAction('', $langs->trans('FieldServiceClassifyBilled'), 'default', $invoiceUrl, '');
			} else {
				$url = $_SERVER['PHP_SELF'].'?id='.((int) $object->id).'&action='.self::ACTION_UNBILLED.'&token='.newToken();
				print dolGetButtonAction('', $langs->trans('FieldServiceInvoices'), 'default', $invoiceUrl, '');
				print dolGetButtonAction('', $langs->trans('FieldServiceClassifyUnbilled'), 'default', $url, '');
			}
		}

		return 0;
	}

	/**
	 * Show the billing state next to the status in the banner of an Intervention.
	 *
	 * This is deliberately a second status dimension. The core Fichinter status
	 * continues to represent operational state (Draft/Validated/Done). Before
	 * completion the billing state adds nothing to it, so it is not shown.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Object of the banner
	 * @param string|null $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function moreHtmlStatus($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->resprints = '';
		if (!is_object($object) || $object->element !== 'fichinter' || empty($object->id)) {
			return 0;
		}

		$state = new FieldServiceWorkOrderState($this->db);
		$state->fetchByIntervention((int) $object->id);
		$billingStatus = $this->getEffectiveBillingStatus($object, $state);
		if ($billingStatus === FieldServiceWorkOrderState::BILLING_OPEN) {
			return 0;
		}

		$langs->load('fieldservice@fieldservice');
		$label = $langs->trans($this->getBillingStatusLabelKey($billingStatus));
		$tooltip = $langs->trans('FieldServiceBillingStatus').': '.$label;
		$this->resprints = ' <span class="classfortooltip" title="'.dol_escape_htmltag($tooltip).'">';
		$this->resprints .= dolGetStatus($label, $label, '', $this->getBillingStatusCode($billingStatus), 6);
		$this->resprints .= '</span>';

		return 0;
	}

	/**
	 * Tell whether the user may change the billing state by hand.
	 * Same right as the core classification of Interventions and orders.
	 *
	 * @param User $user User
	 * @return bool
	 */
	public function canClassifyBilling($user)
	{
		return empty($user->socid) && $user->hasRight('ficheinter', 'creer');
	}

	/**
	 * Return the manual billing action available for a work order.
	 *
	 * @param CommonObject $object Intervention
	 * @param int $billingStatus Effective billing state
	 * @return string ACTION_BILLED, ACTION_UNBILLED or '' when there is none
	 */
	public function getBillingAction($object, $billingStatus)
	{
		// When core manages the billed state itself, its own buttons apply.
		if ($this->hasCoreBilledField() || (int) $object->status === Fichinter::STATUS_BILLED) {
			return '';
		}
		if ($billingStatus === FieldServiceWorkOrderState::BILLING_INVOICED) {
			return self::ACTION_UNBILLED;
		}
		if ((int) $object->status === Fichinter::STATUS_CLOSED && $billingStatus !== FieldServiceWorkOrderState::BILLING_NOT_BILLABLE) {
			return self::ACTION_BILLED;
		}

		return '';
	}

	/**
	 * Return the effective billing state of an Intervention.
	 *
	 * @param CommonObject $object Intervention
	 * @param FieldServiceWorkOrderState $state State, already fetched if stored
	 * @return int
	 */
	public function getEffectiveBillingStatus($object, $state)
	{
		return $this->resolveBillingStatus(
			(int) $object->status,
			property_exists($object, 'billed'),
			property_exists($object, 'billed') ? (int) $object->billed : 0,
			!empty($state->id) ? (int) $state->billing_status : null
		);
	}

	/**
	 * Detect an independent core Intervention billed field.
	 * Legacy Dolibarr stores billed classification in fk_statut instead.
	 *
	 * @return bool
	 */
	private function hasCoreBilledField()
	{
		if ($this->coreHasBilledField !== null) {
			return $this->coreHasBilledField;
		}

		require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
		$probe = new Fichinter($this->db);
		$this->coreHasBilledField = isset($probe->fields['facture']) && property_exists($probe, 'billed');

		return $this->coreHasBilledField;
	}

	/**
	 * Add the billing-state cell to the filter row of the Intervention list.
	 *
	 * The column has no filter, but without this cell every later filter of the
	 * row is shifted one column to the left.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object List object
	 * @param string|null $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListOption($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = '';
		if (($parameters['currentcontext'] ?? '') !== 'interventionlist' || $this->hasCoreBilledField()) {
			return 0;
		}

		$this->resprints = '<td class="liste_titre"></td>';

		return 0;
	}

	/**
	 * Add billing-state column title to Intervention list.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object List object
	 * @param string|null $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListTitle($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->resprints = '';
		if (($parameters['currentcontext'] ?? '') !== 'interventionlist' || $this->hasCoreBilledField()) {
			return 0;
		}

		$langs->load('fieldservice@fieldservice');
		$this->resprints = getTitleFieldOfList('FieldServiceBillingStatus', 0, $_SERVER['PHP_SELF'], '', '', '', '', null, null, 'center ');
		if (isset($parameters['totalarray']) && is_array($parameters['totalarray'])) {
			$parameters['totalarray']['nbfield']++;
		}

		return 0;
	}

	/**
	 * Add billing-state value to each Intervention list row.
	 *
	 * As on the card, nothing is shown before completion. The wide "in progress"
	 * badge only repeated the work status and pushed the list off the screen.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object List object
	 * @param string|null $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListValue($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->resprints = '';
		if (($parameters['currentcontext'] ?? '') !== 'interventionlist' || empty($parameters['obj']->rowid) || $this->hasCoreBilledField()) {
			return 0;
		}

		$langs->load('fieldservice@fieldservice');

		$state = new FieldServiceWorkOrderState($this->db);
		$result = $state->fetchByIntervention((int) $parameters['obj']->rowid);
		if ($result > 0) {
			$billingStatus = (int) $state->billing_status;
		} else {
			$coreStatus = isset($parameters['obj']->fk_statut)
				? (int) $parameters['obj']->fk_statut
				: (isset($parameters['obj']->status) ? (int) $parameters['obj']->status : 0);
			$billingStatus = $this->resolveBillingStatus($coreStatus, false, 0, null);
		}

		$badge = '';
		if ($billingStatus !== FieldServiceWorkOrderState::BILLING_OPEN) {
			$label = $langs->trans($this->getBillingStatusLabelKey($billingStatus));
			$badge = dolGetStatus($label, $label, '', $this->getBillingStatusCode($billingStatus), 2);
		}
		$this->resprints = '<td class="center">'.$badge.'</td>';

		if (isset($parameters['totalarray']) && is_array($parameters['totalarray']) && empty($parameters['i'])) {
			$parameters['totalarray']['nbfield']++;
		}

		return 0;
	}

	/**
	 * Resolve the effective Field Service billing state.
	 *
	 * When the core Fichinter exposes a dedicated billed flag, billed=1 is
	 * authoritative. Otherwise the module keeps its standalone behaviour, so
	 * the core enhancement remains optional.
	 *
	 * @param int $coreStatus Fichinter operational status
	 * @param bool $coreBilledAvailable Whether the core billed flag exists
	 * @param int $coreBilled Core billed flag
	 * @param int|null $storedStatus Stored Field Service billing status
	 * @return int
	 */
	private function resolveBillingStatus($coreStatus, $coreBilledAvailable, $coreBilled, $storedStatus)
	{
		if (($coreBilledAvailable && $coreBilled) || (int) $coreStatus === Fichinter::STATUS_BILLED) {
			return FieldServiceWorkOrderState::BILLING_INVOICED;
		}

		if ($storedStatus !== null) {
			return (int) $storedStatus;
		}

		return ((int) $coreStatus === 3)
			? FieldServiceWorkOrderState::BILLING_PENDING
			: FieldServiceWorkOrderState::BILLING_OPEN;
	}

	/**
	 * Return translation key for a billing state.
	 *
	 * @param int $status Billing state
	 * @return string
	 */
	private function getBillingStatusLabelKey($status)
	{
		switch ((int) $status) {
			case FieldServiceWorkOrderState::BILLING_PENDING:
				return 'FieldServiceBillingPending';
			case FieldServiceWorkOrderState::BILLING_PARTIAL:
				return 'FieldServiceBillingPartial';
			case FieldServiceWorkOrderState::BILLING_INVOICED:
				return 'FieldServiceBillingInvoiced';
			case FieldServiceWorkOrderState::BILLING_NOT_BILLABLE:
				return 'FieldServiceBillingNotBillable';
			case FieldServiceWorkOrderState::BILLING_OPEN:
			default:
				return 'FieldServiceBillingOpen';
		}
	}

	/**
	 * Return Dolibarr status color code.
	 *
	 * @param int $status Billing state
	 * @return string
	 */
	private function getBillingStatusCode($status)
	{
		switch ((int) $status) {
			case FieldServiceWorkOrderState::BILLING_PENDING:
				return 'status1';
			case FieldServiceWorkOrderState::BILLING_PARTIAL:
				return 'status3';
			case FieldServiceWorkOrderState::BILLING_INVOICED:
				return 'status6';
			case FieldServiceWorkOrderState::BILLING_NOT_BILLABLE:
				return 'status4';
			case FieldServiceWorkOrderState::BILLING_OPEN:
			default:
				return 'status0';
		}
	}
}

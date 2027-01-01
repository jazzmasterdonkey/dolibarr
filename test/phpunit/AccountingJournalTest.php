<?php
/* Copyright (C) 2026		Dolibarr contributors
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 *      \file       test/phpunit/AccountingJournalTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test
 *      \remarks    To run this script as CLI:  phpunit filename.php
 */

global $conf, $user, $langs, $db;
require_once dirname(__FILE__).'/CommonClassTest.class.php';
require_once dirname(__FILE__).'/../../htdocs/accountancy/class/accountingjournal.class.php';
require_once dirname(__FILE__).'/../../htdocs/compta/facture/class/facture.class.php';
require_once dirname(__FILE__).'/../../htdocs/compta/paiement/class/paiement.class.php';
require_once dirname(__FILE__).'/../../htdocs/societe/class/societe.class.php';

if (empty($user->id)) {
	print "Load permissions for admin user nb 1\n";
	$user->fetch(1);
	$user->loadRights();
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;


/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class AccountingJournalTest extends CommonClassTest
{
	/**
	 * The unpaid amount of an invoice abandoned or closed because of a bad customer is a loss, with or without the VAT
	 *
	 * @return	void
	 */
	public function testGetBadDebtCustomer()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$conf->global->ACCOUNTING_ACCOUNT_CUSTOMER = '411';
		$conf->global->ACCOUNTING_ACCOUNT_BAD_DEBT = '654';
		$conf->global->ACCOUNTING_ACCOUNT_BAD_DEBT_VAT = '';

		$soc = new Societe($db);
		$soc->name = 'AccountingJournalTest';
		$soc->client = 1;
		$soc->code_client = -1;
		$this->assertGreaterThan(0, $soc->create($user), $soc->errorsToString());

		$abandoned = $this->createInvoice($soc->id, 0);
		$this->assertGreaterThan(0, $abandoned->setCanceled($user, Facture::CLOSECODE_BADDEBT));
		$partial = $this->createInvoice($soc->id, 115);
		$this->assertGreaterThan(0, $partial->setPaid($user, Facture::CLOSECODE_BADDEBT));
		$other = $this->createInvoice($soc->id, 0);
		$this->assertGreaterThan(0, $other->setCanceled($user, Facture::CLOSECODE_ABANDONED));

		$journal = new AccountingJournal($db);
		$journal->code = 'OD';
		$journal->label = 'MiscellaneousOperations';
		$journal->nature = 1;

		// VAT included in the loss
		$data = $journal->getBadDebtCustomer($user, 'bookkeeping');
		$this->assertIsArray($data);
		$this->assertArrayNotHasKey($other->id, $data);
		$this->assertSame(array(array('654', 230.0, 0.0), array('411', 0.0, 230.0)), $this->summarize($data[$abandoned->id]));
		$this->assertSame(array(array('654', 115.0, 0.0), array('411', 0.0, 115.0)), $this->summarize($data[$partial->id]));

		// VAT to recover, one line for each rate
		$conf->global->ACCOUNTING_ACCOUNT_BAD_DEBT_VAT = '4457';
		$data = $journal->getBadDebtCustomer($user, 'bookkeeping');
		$this->assertSame(array(array('654', 200.0, 0.0), array('4457', 20.0, 0.0), array('4457', 10.0, 0.0), array('411', 0.0, 230.0)), $this->summarize($data[$abandoned->id]));
		$this->assertSame(array(array('654', 100.0, 0.0), array('4457', 10.0, 0.0), array('4457', 5.0, 0.0), array('411', 0.0, 115.0)), $this->summarize($data[$partial->id]));
	}

	/**
	 * Create a validated invoice of 230 with two VAT rates
	 *
	 * @param	int		$socid		Id of the customer
	 * @param	float	$payment	Amount already paid
	 * @return	Facture
	 */
	private function createInvoice($socid, $payment)
	{
		global $db, $user;

		$invoice = new Facture($db);
		$invoice->socid = $socid;
		$invoice->type = Facture::TYPE_STANDARD;
		$invoice->date = dol_now();
		$invoice->cond_reglement_id = 1;
		$this->assertGreaterThan(0, $invoice->create($user), $invoice->errorsToString());
		$this->assertGreaterThan(0, $invoice->addline('Line 1', 100, 1, 20), $invoice->errorsToString());
		$this->assertGreaterThan(0, $invoice->addline('Line 2', 100, 1, 10), $invoice->errorsToString());
		$this->assertGreaterThan(0, $invoice->fetch($invoice->id));
		$this->assertGreaterThan(0, $invoice->validate($user), $invoice->errorsToString());

		if ($payment > 0) {
			$paiement = new Paiement($db);
			$paiement->datepaye = dol_now();
			$paiement->amounts = array($invoice->id => $payment);
			$paiement->paiementid = 2;
			$this->assertGreaterThan(0, $paiement->create($user), $paiement->errorsToString());
		}

		return $invoice;
	}

	/**
	 * Keep the account, the debit and the credit of the lines of an entry
	 *
	 * @param	array<string,mixed>	$element	Element returned by the journal
	 * @return	array<int,array{0:string,1:float,2:float}>
	 */
	private function summarize($element)
	{
		$result = array();
		foreach ($element['blocks'] as $lines) {
			foreach ($lines as $line) {
				$result[] = array((string) $line['numero_compte'], (float) $line['debit'], (float) $line['credit']);
			}
		}

		return $result;
	}
}

<?php
/* Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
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
 * \file       fiscalprn/class/protocol/tfhkamodelprofile.class.php
 * \ingroup    fiscalprn
 * \brief      Hardware capability and field-length profiles for TFHKA VE fiscal printers.
 */

/**
 * Model capability profile based on TFHKA Venezuela Protocol Manual V8.5.0 (Tables 19, 22, 27, 35).
 */
class TfhkaModelProfile
{
	/** @var string */
	public $modelCode;

	/** @var string */
	public $label;

	/** @var string */
	public $family;

	/** @var int */
	public $maxItemDescLength;

	/** @var int */
	public $maxRifLength;

	/** @var int */
	public $maxNameLength;

	/** @var int */
	public $maxExtraLineLength;

	/** @var int */
	public $maxCommentLength;

	/** @var int */
	public $maxPaymentMethods;

	/** @var bool */
	public $supportsFlag21Extended;

	/** @var bool */
	public $supportsDebitNote;

	/** @var bool */
	public $supportsTax4Perceived;

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $props Profile attributes
	 */
	public function __construct(array $props)
	{
		$this->modelCode = (string) $props['modelCode'];
		$this->label = (string) $props['label'];
		$this->family = (string) $props['family'];
		$this->maxItemDescLength = (int) $props['maxItemDescLength'];
		$this->maxRifLength = (int) $props['maxRifLength'];
		$this->maxNameLength = (int) $props['maxNameLength'];
		$this->maxExtraLineLength = (int) $props['maxExtraLineLength'];
		$this->maxCommentLength = (int) $props['maxCommentLength'];
		$this->maxPaymentMethods = (int) $props['maxPaymentMethods'];
		$this->supportsFlag21Extended = (bool) $props['supportsFlag21Extended'];
		$this->supportsDebitNote = (bool) $props['supportsDebitNote'];
		$this->supportsTax4Perceived = (bool) $props['supportsTax4Perceived'];
	}

	/**
	 * Return all supported printer model profiles.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function getCatalog(): array
	{
		return array(
			'SRP350' => array(
				'modelCode' => 'SRP350',
				'label' => 'Bixolon SRP-350 / Emulador VFP HKA',
				'family' => 'B',
				'maxItemDescLength' => 37,
				'maxRifLength' => 47,
				'maxNameLength' => 43,
				'maxExtraLineLength' => 56,
				'maxCommentLength' => 40,
				'maxPaymentMethods' => 16,
				'supportsFlag21Extended' => false,
				'supportsDebitNote' => false,
				'supportsTax4Perceived' => false,
			),
			'HKA80' => array(
				'modelCode' => 'HKA80',
				'label' => 'The Factory HKA HKA-80',
				'family' => 'A',
				'maxItemDescLength' => 127,
				'maxRifLength' => 40,
				'maxNameLength' => 40,
				'maxExtraLineLength' => 40,
				'maxCommentLength' => 40,
				'maxPaymentMethods' => 24,
				'supportsFlag21Extended' => true,
				'supportsDebitNote' => true,
				'supportsTax4Perceived' => true,
			),
			'SRP812' => array(
				'modelCode' => 'SRP812',
				'label' => 'Bixolon SRP-812',
				'family' => 'A',
				'maxItemDescLength' => 127,
				'maxRifLength' => 40,
				'maxNameLength' => 40,
				'maxExtraLineLength' => 40,
				'maxCommentLength' => 40,
				'maxPaymentMethods' => 24,
				'supportsFlag21Extended' => true,
				'supportsDebitNote' => true,
				'supportsTax4Perceived' => true,
			),
			'DT230' => array(
				'modelCode' => 'DT230',
				'label' => 'The Factory HKA DT-230',
				'family' => 'A',
				'maxItemDescLength' => 127,
				'maxRifLength' => 40,
				'maxNameLength' => 40,
				'maxExtraLineLength' => 40,
				'maxCommentLength' => 40,
				'maxPaymentMethods' => 24,
				'supportsFlag21Extended' => true,
				'supportsDebitNote' => true,
				'supportsTax4Perceived' => true,
			),
			'PP9PLUS' => array(
				'modelCode' => 'PP9PLUS',
				'label' => 'Aclas PP9 / PP9-PLUS',
				'family' => 'A',
				'maxItemDescLength' => 120,
				'maxRifLength' => 38,
				'maxNameLength' => 34,
				'maxExtraLineLength' => 40,
				'maxCommentLength' => 40,
				'maxPaymentMethods' => 24,
				'supportsFlag21Extended' => true,
				'supportsDebitNote' => true,
				'supportsTax4Perceived' => true,
			),
			'HKA112' => array(
				'modelCode' => 'HKA112',
				'label' => 'The Factory HKA HKA-112',
				'family' => 'B',
				'maxItemDescLength' => 116,
				'maxRifLength' => 40,
				'maxNameLength' => 40,
				'maxExtraLineLength' => 40,
				'maxCommentLength' => 40,
				'maxPaymentMethods' => 16,
				'supportsFlag21Extended' => false,
				'supportsDebitNote' => false,
				'supportsTax4Perceived' => false,
			),
		);
	}

	/**
	 * Build a model profile from its code (defaults to HKA80 if unknown? No: throws on invalid? Let's fallback only on empty, else normalize).
	 *
	 * @param string $modelCode Printer model identifier
	 * @return TfhkaModelProfile
	 */
	public static function fromModel(string $modelCode): TfhkaModelProfile
	{
		$normalized = strtoupper(str_replace(array('-', '_', ' '), '', trim($modelCode)));
		if ($normalized === 'PP9') {
			$normalized = 'PP9PLUS';
		}
		$catalog = self::getCatalog();
		if (!isset($catalog[$normalized])) {
			throw new \InvalidArgumentException('Unsupported TFHKA printer model: '.$modelCode);
		}
		return new self($catalog[$normalized]);
	}
}

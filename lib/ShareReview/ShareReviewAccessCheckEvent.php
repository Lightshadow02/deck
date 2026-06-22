<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\ShareReview;

use OCP\EventDispatcher\Event;

class ShareReviewAccessCheckEvent extends Event {

	private bool $handled = false;
	private bool $granted = false;
	private ?string $reason = null;

	public function grantAccess(): void {
		if ($this->handled && !$this->granted) {
			return; // a prior denyAccess() cannot be escalated to a grant — deny wins
		}
		$this->handled = true;
		$this->granted = true;
	}

	public function denyAccess(string $reason): void {
		$this->handled = true;
		$this->granted = false;
		$this->reason = $reason;
	}

	public function isHandled(): bool {
		return $this->handled;
	}
	public function isGranted(): bool {
		return $this->granted;
	}
	public function getReason(): ?string {
		return $this->reason;
	}
}

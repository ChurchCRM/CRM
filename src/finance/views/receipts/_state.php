<?php

use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;

/** The badge each register view shows for a receipt's state. */
return static fn (CanadianDonationReceipt $receipt): string => match ($receipt->getState()) {
    CanadianDonationReceipt::STATE_ISSUED => '<span class="badge bg-success-lt text-success">' . gettext('Issued') . '</span>',
    CanadianDonationReceipt::STATE_PREPARED => '<span class="badge bg-warning-lt text-warning">' . gettext('Prepared, not issued') . '</span>',
    default => '<span class="badge bg-danger text-white">' . CanadianDonationReceipt::LABEL_CANCELLED . '</span>',
};

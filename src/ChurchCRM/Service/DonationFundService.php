<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\DonationFundNotFoundException;
use ChurchCRM\model\ChurchCRM\DonationFund;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\ExpenseQuery;
use ChurchCRM\model\ChurchCRM\FundRaiserQuery;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\AuthService;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Propel;

class DonationFundService
{
    /**
     * Get active funds as a legacy stdClass array.
     *
     * @deprecated Use getAll() for ORM-based access.
     *
     * @return \stdClass[]
     */
    public function getActiveFunds(): array
    {
        AuthService::requireUserGroupMembership('bFinance');
        $funds = [];
        $activeFunds = DonationFundQuery::create()
            ->filterByActive('true')
            ->orderByOrder()
            ->find();
        foreach ($activeFunds as $donationFund) {
            $fund = new \stdClass();
            $fund->ID = $donationFund->getId();
            $fund->Name = $donationFund->getName();
            $fund->Description = $donationFund->getDescription();
            $funds[] = $fund;
        }

        return $funds;
    }

    /**
     * Get all active donation funds ordered by fund order.
     *
     * @return ObjectCollection Collection of DonationFund objects
     */
    public function getAll(): ObjectCollection
    {
        return DonationFundQuery::create()
            ->filterByActive('true')
            ->orderByOrder()
            ->find();
    }

    /**
     * Get all donation funds (including inactive) ordered by fund order.
     *
     * @return ObjectCollection Collection of DonationFund objects
     */
    public function getAllFunds(): ObjectCollection
    {
        return DonationFundQuery::create()
            ->orderByOrder()
            ->find();
    }

    /**
     * Get total count of all donation funds.
     */
    public function getCount(): int
    {
        return DonationFundQuery::create()->count();
    }

    /**
     * Create a new donation fund.
     *
     * @param string $name   Fund name (max 30 chars)
     * @param string $desc   Fund description (max 100 chars)
     * @param bool   $active Whether the fund is active (default true)
     * @param string|null $category Optional category label (max 50 chars)
     * @return DonationFund The newly created fund
     * @throws \InvalidArgumentException if name is empty or already exists, or category is too long
     */
    public function createFund(string $name, string $desc, bool $active = true, ?string $category = null, ?int $batchId = null): DonationFund
    {
        $name = InputUtils::sanitizeText($name);
        if ($name === '') {
            throw new \InvalidArgumentException('Fund name cannot be empty.');
        }

        $existing = DonationFundQuery::create()->findOneByName($name);
        if ($existing !== null) {
            throw new \InvalidArgumentException("A fund named '{$name}' already exists.");
        }

        $maxOrderFund = DonationFundQuery::create()
            ->orderByOrder('desc')
            ->findOne();
        $nextOrder = $maxOrderFund !== null ? $maxOrderFund->getOrder() + 1 : 1;

        $fund = new DonationFund();
        $fund->setName($name);
        $fund->setDescription(InputUtils::sanitizeText($desc));
        $fund->setActive($active ? 'true' : 'false');
        $fund->setCategory($this->normalizeCategory($category));
        $fund->setOrder($nextOrder);
        $fund->setImportBatchId($batchId);
        $fund->save();

        return $fund;
    }

    /**
     * Update an existing donation fund's editable fields.
     *
     * Supported keys in $data: 'name', 'description', 'active', 'category' (null or '' clears it).
     *
     * @param int                  $id   Fund ID
     * @param array<string, mixed> $data Associative array of fields to update
     * @return DonationFund The updated fund
     * @throws \InvalidArgumentException if fund not found or name is invalid
     */
    public function updateFund(int $id, array $data): DonationFund
    {
        $fund = DonationFundQuery::create()->findOneById($id);
        if ($fund === null) {
            throw new DonationFundNotFoundException("Donation fund with ID {$id} not found.");
        }

        if (array_key_exists('name', $data)) {
            $name = InputUtils::sanitizeText((string) $data['name']);
            if ($name === '') {
                throw new \InvalidArgumentException('Fund name cannot be empty.');
            }
            // Reject rename to a name already used by another fund
            $existing = DonationFundQuery::create()->findOneByName($name);
            if ($existing !== null && (int) $existing->getId() !== $id) {
                throw new \InvalidArgumentException("A fund named '{$name}' already exists.");
            }
            $fund->setName($name);
        }

        if (array_key_exists('description', $data)) {
            $fund->setDescription(InputUtils::sanitizeText((string) $data['description']));
        }

        if (array_key_exists('active', $data)) {
            $fund->setActive($data['active'] ? 'true' : 'false');
        }

        if (array_key_exists('category', $data)) {
            $fund->setCategory($this->normalizeCategory($data['category']));
        }

        $fund->save();

        return $fund;
    }

    /**
     * Delete a donation fund.
     *
     * @param int $id Fund ID
     * @throws \InvalidArgumentException if fund not found
     * @throws \DomainException if the fund is in use
     */
    public function deleteFund(int $id): void
    {
        $con = Propel::getWriteConnection(DonationFundTableMap::DATABASE_NAME);
        $con->transaction(function () use ($id, $con): void {
            $fund = DonationFundQuery::create()->filterById($id)->lockForUpdate()->findOne($con);
            if ($fund === null) {
                throw new DonationFundNotFoundException("Donation fund with ID {$id} not found.");
            }

            $pledgeCount = PledgeQuery::create()->filterByFundId($id)->count($con);
            if ($pledgeCount > 0) {
                throw new \DomainException(gettext('Cannot delete donation fund: it is still referenced by one or more pledges.'));
            }

            if (FundRaiserQuery::create()->filterByFundId($id)->exists($con)) {
                throw new \DomainException(sprintf(gettext('Still in use: %s.'), gettext('Fundraisers')));
            }

            if (ExpenseQuery::create()->filterByFundId($id)->exists($con)) {
                throw new \DomainException(sprintf(gettext('Still in use: %s.'), gettext('Expenses')));
            }

            if (ExpenseCategoryQuery::create()->filterByFundId($id)->exists($con)) {
                throw new \DomainException(sprintf(gettext('Still in use: %s.'), gettext('Expense Categories')));
            }

            $fund->delete($con);

            // Renumber the remaining funds to keep order contiguous
            $remainingFunds = DonationFundQuery::create()
                ->orderByOrder()
                ->find($con);

            $currentOrder = 1;
            foreach ($remainingFunds as $remainingFund) {
                $remainingFund->setOrder($currentOrder++);
                $remainingFund->save($con);
            }
        });
    }

    /**
     * Move a donation fund up or down in the display order.
     *
     * @param int    $id        Fund ID
     * @param string $direction Either 'up' or 'down'
     * @throws \InvalidArgumentException if fund not found or direction is invalid
     */
    public function reorderFund(int $id, string $direction): void
    {
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new \InvalidArgumentException("Direction must be 'up' or 'down'.");
        }

        $fund = DonationFundQuery::create()->findOneById($id);
        if ($fund === null) {
            throw new DonationFundNotFoundException("Donation fund with ID {$id} not found.");
        }

        $currentOrder = $fund->getOrder();

        if ($direction === 'up' && $currentOrder > 1) {
            $previousFund = DonationFundQuery::create()
                ->filterByOrder($currentOrder - 1)
                ->findOne();

            if ($previousFund !== null) {
                $fund->setOrder($currentOrder - 1);
                $previousFund->setOrder($currentOrder);
                $fund->save();
                $previousFund->save();
            }
        } elseif ($direction === 'down') {
            $nextFund = DonationFundQuery::create()
                ->filterByOrder($currentOrder + 1)
                ->findOne();

            if ($nextFund !== null) {
                $fund->setOrder($currentOrder + 1);
                $nextFund->setOrder($currentOrder);
                $fund->save();
                $nextFund->save();
            }
        }
    }

    /**
     * Distinct non-empty category labels, sorted.
     *
     * @return string[]
     */
    public function getCategories(): array
    {
        $funds = DonationFundQuery::create()
            ->orderByCategory()
            ->orderByName()
            ->find();

        $categories = [];
        foreach ($funds as $fund) {
            $category = $fund->getCategory();
            if ($category !== null && $category !== '' && !isset($categories[$category])) {
                $categories[$category] = true;
            }
        }

        return array_keys($categories);
    }

    /**
     * Group funds by category: named categories sorted by label, then uncategorized under the '' key.
     *
     * @param iterable<DonationFund> $funds
     * @return array<string, DonationFund[]>
     */
    public function groupByCategory(iterable $funds): array
    {
        $groups = [];
        $uncategorized = [];
        foreach ($funds as $fund) {
            $category = (string) $fund->getCategory();
            if ($category === '') {
                $uncategorized[] = $fund;
            } else {
                $groups[$category][] = $fund;
            }
        }
        ksort($groups);
        if ($uncategorized !== []) {
            $groups[''] = $uncategorized;
        }

        return $groups;
    }

    /**
     * Rename a category on every fund that uses it. Renaming onto an existing category merges them.
     *
     * @return int Number of funds updated
     * @throws \InvalidArgumentException if either name is empty or the new name is too long
     */
    public function renameCategory(string $name, string $newName): int
    {
        $name = $this->normalizeCategory($name);
        $newName = $this->normalizeCategory($newName);
        if ($name === null || $newName === null) {
            throw new \InvalidArgumentException('Category name cannot be empty.');
        }

        return DonationFundQuery::create()->filterByCategory($name)->update(['Category' => $newName]);
    }

    /**
     * Remove a category from every fund that uses it; the funds become uncategorized.
     *
     * @return int Number of funds updated
     */
    public function deleteCategory(string $name): int
    {
        $name = $this->normalizeCategory($name);
        if ($name === null) {
            throw new \InvalidArgumentException('Category name cannot be empty.');
        }

        return DonationFundQuery::create()->filterByCategory($name)->update(['Category' => null]);
    }

    private function normalizeCategory(?string $category): ?string
    {
        $category = InputUtils::sanitizeText((string) $category);
        if ($category === '') {
            return null;
        }
        if (mb_strlen($category) > 50) {
            throw new \InvalidArgumentException('Category cannot be longer than 50 characters.');
        }

        return $category;
    }
}

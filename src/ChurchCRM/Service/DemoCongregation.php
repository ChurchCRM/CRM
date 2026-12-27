<?php

namespace ChurchCRM\Service;

use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

final class DemoCongregation
{
    private const int SEED = 12120;
    private const int REFERENCE_YEAR = 2026;
    private const array AREA_CODES = [816, 975, 913, 660, 573, 314, 557, 417, 636, 785];

    private const array LAST_NAMES = [
        'Ahmed', 'Allen', 'Alvarez', 'Baker', 'Bennett', 'Brooks', 'Campbell', 'Castillo', 'Chen', 'Choi',
        'Coleman', 'Cooper', 'Davis', 'Diaz', 'Edwards', 'Foster', 'Garcia', 'Gomez', 'Gray', 'Green',
        'Haddad', 'Hall', 'Hayes', 'Hernandez', 'Hill', 'Hughes', 'Jackson', 'Johnson', 'Khan', 'Kim',
        'Lee', 'Lewis', 'Lopez', 'Martin', 'Miller', 'Moore', 'Morales', 'Morgan', 'Nguyen', 'Okafor',
        'Ortiz', 'Owens', 'Park', 'Patel', 'Phillips', 'Ramirez', 'Reed', 'Reyes', 'Rivera', 'Ross',
        'Santos', 'Shah', 'Singh', 'Smith', 'Stewart', 'Taylor', 'Tran', 'Turner', 'Walker', 'Wright',
    ];

    private const array FIRST_NAMES = [
        'female' => [
            'Aisha', 'Amara', 'Angela', 'Aurora', 'Camila', 'Carmen', 'Charlotte', 'Chloe', 'Diana', 'Eleanor',
            'Elena', 'Fatima', 'Gloria', 'Grace', 'Hannah', 'Harper', 'Hazel', 'Iris', 'Jasmine', 'Julia',
            'Katherine', 'Layla', 'Linda', 'Lucia', 'Maya', 'Mei', 'Nadia', 'Naomi', 'Nora', 'Olivia',
            'Priya', 'Rachel', 'Rosa', 'Sofia', 'Tessa', 'Valeria', 'Vivian', 'Yuna', 'Zahra', 'Zoe',
        ],
        'male' => [
            'Aaron', 'Adam', 'Amir', 'Anthony', 'Benjamin', 'Carlos', 'Daniel', 'David', 'Diego', 'Elias',
            'Elijah', 'Ethan', 'Felix', 'Gabriel', 'Henry', 'Isaac', 'Jack', 'James', 'Jin', 'Jorge',
            'Julian', 'Leo', 'Liam', 'Louis', 'Lucas', 'Malik', 'Mateo', 'Micah', 'Noah', 'Omar',
            'Oscar', 'Philip', 'Ravi', 'Samuel', 'Sebastian', 'Theo', 'Victor', 'Walter', 'Yusuf', 'Zain',
        ],
    ];

    /** @return list<array<string, mixed>> */
    public static function families(string $addressFile): array
    {
        // Keep address rows in order so household contacts and envelope numbers stay stable.
        // Address points come from Kansas City's public Land Bank residential vacant parcel inventory:
        // https://data.kcmo.org/d/2ebw-sp7f
        $rows = file($addressFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($rows === false) {
            throw new RuntimeException('Could not read the demo congregation addresses');
        }

        $families = [];
        $phoneSequence = 0;
        foreach (array_slice($rows, 1) as $index => $row) {
            [$street, $zip, $latitude, $longitude] = str_getcsv($row, escape: '');
            $random = new Randomizer(new Mt19937(self::SEED + $index));
            $familyId = $index + 1;
            $lastName = self::LAST_NAMES[$random->getInt(0, count(self::LAST_NAMES) - 1)];

            $household = $random->getInt(1, 100);
            $hasSpouse = $household > 32;
            $hasChildren = $household > 58;
            $headAge = $hasChildren ? $random->getInt(25, 55) : $random->getInt(19, 87);
            $spouseAge = max(18, $headAge + $random->getInt(-5, 5));
            $headGender = $random->getInt(0, 1) === 0 ? 'female' : 'male';
            $roster = [[$headAge, 1, $headGender]];
            if ($hasSpouse) {
                $roster[] = [$spouseAge, 2, $headGender === 'female' ? 'male' : 'female'];
            }
            if ($hasChildren) {
                $oldestChildAge = min(17, min($headAge, $spouseAge) - 18);
                $childCount = $random->getInt(1, 3);
                for ($child = 0; $child < $childCount; $child++) {
                    $roster[] = [$random->getInt(0, $oldestChildAge), 3, null];
                }
            }
            if ($household > 91) {
                $roster[] = [$random->getInt(max(60, $headAge + 19), 93), 4, null];
            }

            $participation = $random->getInt(1, 100);
            $classification = match (true) {
                $participation <= 61 => 'Member',
                $participation <= 83 => 'Regular Attender',
                $participation <= 96 => 'Guest',
                default => 'Non-Attender',
            };
            $joinedYear = match ($classification) {
                'Member' => $random->getInt(1998, self::REFERENCE_YEAR),
                'Regular Attender', 'Non-Attender' => $random->getInt(2012, self::REFERENCE_YEAR),
                default => $random->getInt(self::REFERENCE_YEAR - 1, self::REFERENCE_YEAR),
            };
            $joined = sprintf('%d-%02d-%02d', $joinedYear, $random->getInt(1, $joinedYear === self::REFERENCE_YEAR ? 11 : 12), $random->getInt(1, 28));
            $hasEnvelope = $participation <= 83 && $random->getInt(1, 100) <= 75;

            $members = [];
            $usedNames = [];
            foreach ($roster as $slot => [$age, $role, $gender]) {
                $gender ??= $random->getInt(0, 1) === 0 ? 'female' : 'male';
                $names = self::FIRST_NAMES[$gender];
                do {
                    $firstName = $names[$random->getInt(0, count($names) - 1)];
                } while (isset($usedNames[$firstName]));
                $usedNames[$firstName] = true;

                $birthYear = self::REFERENCE_YEAR - $age;
                $birthMonth = $random->getInt(1, $age === 0 ? 11 : 12);
                $birthDay = $random->getInt(1, 28);
                $birthDate = sprintf('%d-%02d-%02d', $birthYear, $birthMonth, $birthDay);
                $entered = max($joined, $birthDate);
                $personNumber = $familyId * 10 + $slot;
                $emailChance = $age >= 18 ? 88 : ($age >= 13 ? 35 : 0);
                $cellChance = $age >= 18 ? 83 : ($age >= 13 ? 45 : 0);
                $members[] = [
                    'externalId' => sprintf('P-%05d', 10000 + $personNumber),
                    'firstName' => $firstName,
                    'lastName' => $lastName,
                    'gender' => $gender,
                    'familyRole' => $role,
                    'birthYear' => $birthYear,
                    'birthMonth' => $birthMonth,
                    'birthDay' => $birthDay,
                    'classification' => $classification,
                    'createdAt' => $entered,
                    'membershipDate' => $classification === 'Member' ? $entered : null,
                    'email' => $random->getInt(1, 100) <= $emailChance
                        ? strtolower("$firstName.$lastName.$personNumber@example.org")
                        : null,
                    'cellPhone' => $random->getInt(1, 100) <= $cellChance
                        ? self::phone($phoneSequence++)
                        : null,
                    'envelope' => $age >= 18 && $hasEnvelope ? 1000 + $personNumber : null,
                ];
            }

            $families[] = [
                'externalId' => sprintf('F-%05d', 10000 + $familyId),
                'name' => $lastName,
                'address' => [
                    'line1' => $street,
                    'city' => 'Kansas City',
                    'state' => 'MO',
                    'zip' => $zip,
                    'country' => 'United States',
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ],
                'contact' => ['phone' => ['home' => $random->getInt(1, 100) <= 28 ? self::phone($phoneSequence++) : null]],
                'createdAt' => $joined,
                'envelope' => $members[0]['envelope'] ?? 0,
                'members' => $members,
            ];
        }

        return $families;
    }

    private static function phone(int $index): string
    {
        // Each area code contributes the 100 fictitious 555-0100 through 555-0199 numbers.
        return sprintf('(%d) 555-%04d', self::AREA_CODES[intdiv($index, 100) % count(self::AREA_CODES)], 100 + $index % 100);
    }
}

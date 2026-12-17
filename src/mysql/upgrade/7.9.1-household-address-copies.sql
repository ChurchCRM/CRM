-- Import #13421 put the household address and home phone on each member as well as the family.
-- A member's own copy wins over the family's, so later family moves did not reach those people.
-- Clear a member's value only when it is blank or the same as the family's; keep a private one.
UPDATE person_per p
INNER JOIN family_fam f ON p.per_fam_ID = f.fam_ID
SET
  p.per_Address1 = CASE WHEN COALESCE(p.per_Address1, '') = '' OR p.per_Address1 = f.fam_Address1 THEN NULL ELSE p.per_Address1 END,
  p.per_Address2 = CASE WHEN COALESCE(p.per_Address2, '') = '' OR p.per_Address2 = f.fam_Address2 THEN NULL ELSE p.per_Address2 END,
  p.per_City = CASE WHEN COALESCE(p.per_City, '') = '' OR p.per_City = f.fam_City THEN NULL ELSE p.per_City END,
  p.per_State = CASE WHEN COALESCE(p.per_State, '') = '' OR p.per_State = f.fam_State THEN NULL ELSE p.per_State END,
  p.per_Zip = CASE WHEN COALESCE(p.per_Zip, '') = '' OR p.per_Zip = f.fam_Zip THEN NULL ELSE p.per_Zip END,
  p.per_Country = CASE WHEN COALESCE(p.per_Country, '') = '' OR p.per_Country = f.fam_Country THEN NULL ELSE p.per_Country END,
  p.per_HomePhone = CASE WHEN COALESCE(p.per_HomePhone, '') = '' OR p.per_HomePhone = f.fam_HomePhone THEN NULL ELSE p.per_HomePhone END
WHERE p.per_fam_ID > 0;

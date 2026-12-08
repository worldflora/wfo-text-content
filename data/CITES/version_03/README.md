# CITES Data - Version 3

Having discussed at length with Ronell Klopper we have moved to having a single list of taxa that are 
listed somewhere in a CITES index. This is because we can't reliable allow for the different rules
that state where a taxon might occur.

## Notes on creation of CITES list file

This is currently a manual process but should be quite fast as it will only require name matching any newly added species.

The method relies on maintain a WFO ID to CITES ID mapping file that is stored in the working/ directory.

Download the Plantae for all Appendix from the Species+ website. https://www.speciesplus.net/ Currently this must be done manually.

Place the file in the raw/ directory and rename it to something like cites_listings_2026-12-03.csv

Create a new SQLite database in your favourite SQLite client.

Import the newly downloaded CITES listing file and the wfo_cites_id_mapping.csv files as separate tables.

Run an SQL query like this one to get a 

```
create table cites_not_matched  as 
select c.*, concat_ws(' ', c.`Scientific Name`, c.`Author`) as cites_name_full from `cites_listings_2026-12-03` as c
left join wfo_cites_id_mapping as m
on m.cites_id = c.Id
where m.wfo_id is null
```

This will give you a table of non-matched cites names that you can run through the name [matching service](https://list.worldfloraonline.org) followed by the ID expander to add the extra columns that are listed below (role, path, accepted name etc).

You can then import that CSV output into SQLite and insert the new matches into the mapping table like this.

```

INSERT INTO wfo_cites_id_mapping (
	wfo_id,
	cites_id,
	wfo_full_name,
	wfo_role,
	wfo_accepted_name_id,
	wfo_accepted_name_full,
	cites_name,
	cites_author,
	cites_name_full,
	cites_genus,
	cites_family,
	cites_order,
	speciesplus_url,
	wfo_release,
	wfo_genus,
	wfo_placement_name_path
) 
SELECT 
        m.wfo_id as wfo_id,
        c.Id as cites_id,
        m.wfo_id as wfo_id,
        c.Id as cites_id,
        m.wfo_full_name,
        m.wfo_role,
        m.wfo_accepted_name_id,
        m.wfo_accepted_name_full,
        c.`Scientific Name`  as cites_name,
        c.`Author` as cites_author,
        concat_ws(' ', c.`Scientific Name`, c.`Author`) as cites_name_full,
        c.`Genus` as cites_genus,
        c.`Family` as cites_family,
        c.`Order` as cites_order,
        concat('https://speciesplus.net/species#/taxon_concepts/', c.id  ,'/legal') as speciesplus_url,
        m.wfo_release,
        m.wfo_genus,
        m.wfo_placement_name_path
FROM new_matches as m
JOIN `cites_listings_2026-12-03` as c
ON m.cites_id = c.id
WHERE m.wfo_id IS NOT null
```
Now you are ready to produce the output. This is simply a copy of all the matched rows in the CITES downloaded file prepended by the WFO ID and the full WFO name.

```
create table cites_listings as
select 
	m.wfo_id, m.wfo_full_name, m.speciesplus_url, c.*
from 
	wfo_cites_id_mapping as m
 left join 
	`cites_listings_2026-12-03` as c
 on m.cites_id = c.Id
```

Note this has a left join in it. That is because there are around 50 higher taxa that are in the WFO mapping table but not in the CITES Species+ download. Species+ just does species but CITES has rules that apply to whole families and
genera and we want to tag those in the interface.

Export cites_listings table to cites_listings.csv in the out/ directory. Compress it and discard the unzipped file.

Job done.

Rows that can't be matched can be fixed in discussion with Ronell and experts at CITES.

## Issues that need thinking about

We don't have much information in the higher taxa about why they are there. So all Orchids are at least Appendix II but we only have a link to Orchidaceae in Species+ that has no explanation of the listing of the family.

This whole thing should maybe be more automated, unless we just update it once a year.


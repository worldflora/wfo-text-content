<?php

/*

This is a run once script to generate the initial country files from other files
within the repository.

*/

$gbif_path = '../../../GBIF/parsed_occurrences_01/out/countries/';
$wcvp_path = '../../../wcvp/geography/out/iso_countries/';

// build a list of the country ISO letters to work through.
$iso_codes = array();
$in = fopen('../raw/countries-iso-wiki.csv', 'r');
$header = fgetcsv($in, escape: "\\"); // throw out the header
while($line = fgetcsv($in, escape: "\\")){
    $file_name = "{$line[4]}_" . preg_replace('/[^A-Za-z]/', '_', $line[1]);
    $file_name = preg_replace('/__/', '_', $file_name);
    $file_name = preg_replace('/_$/', '', $file_name);
    $iso_codes[$line[4]] = '../out/' . $file_name . ".csv";
}
fclose($in);

// work through the codes and get the files from the different places

foreach ($iso_codes as $code => $file_name) {

    // only do new ones - so we can handle restarts
    if(file_exists($file_name)) continue;

    $out_matrix = array();

    echo "\n\n$code\t$file_name\n";

    // just read in the gbif file
    $gbif_file_path = "{$gbif_path}{$code}.csv.zip";
    if(file_exists($gbif_file_path)){
        echo "\tGBIF";
        $in = fopen("zip://{$gbif_file_path}#{$code}.csv", 'r');
        $header = fgetcsv($in, escape: "\\"); // throw out the header
        while($line = fgetcsv($in, escape: "\\")){
            $out_matrix[$line[0]] = array(
                "GBIF_specimens_2026" => $line[3],
                "WCVP_TDWG_2026" => null,
                'recorded_as' => ''
            );
        }
        fclose($in);
    } 
    else echo "\t----";

    // do the same with the wcvp file
    $wcvp_file_path = "{$wcvp_path}{$code}.csv.zip";
    if(file_exists($wcvp_file_path)){
        echo "\tWCVP";
        $in = fopen("zip://{$wcvp_file_path}#{$code}.csv", 'r');
        $header = fgetcsv($in, escape: "\\"); // throw out the header
        while($line = fgetcsv($in, escape: "\\")){

            // if GBIF didn't add it then we do
            if(!isset($out_matrix[$line[0]])){
                $out_matrix[$line[0]] = array(
                    "GBIF_specimens_2026" => 0,
                    'recorded_as' => ''
                );
            }  // they may repeat

            // just in case the same taxon is in multiple times for different TDWG codes
            if(isset($out_matrix[$line[0]]["WCVP_TDWG_2026"])){
                $out_matrix[$line[0]]["WCVP_TDWG_2026"] .= ",{$line[2]}";
            }else{
                $out_matrix[$line[0]]["WCVP_TDWG_2026"] = $line[2];
            }
                
        }
        fclose($in);
    } 
    else echo "\t----";

    foreach ($out_matrix as $wfo => $values) {

            // now we have a matrix of wfo_ids and where they came from
            // we want to convert that into accepted names with some 
            // details about them.
            // do this with a simple graphql query

            $graph_ql_query = '
            query NameFetch($id: String!){ 
                taxonNameById(nameId: $id){
                id
                role
                rank
                fullNameStringPlain
                currentPreferredUsage{
                        hasName{
                            id
                            role
                            rank
                            fullNameStringPlain
                            fullNameStringNoAuthorsPlain
                        }
                        path{
                            id
                            hasName{
                                    rank
                                    fullNameStringNoAuthorsPlain
                                }
                            }
                    }
                }
            }
            ';

            $graph_ql_variables = (object)array('id' => $wfo);

            $payload = (object) array(
                'query' => $graph_ql_query,
                'variables' => $graph_ql_variables
            );

            echo $wfo . "\n";

            $ch = curl_init( "http://localhost:2000/gql.php" );
            # Setup request to send json via POST.
            curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode($payload) );
            curl_setopt( $ch, CURLOPT_HTTPHEADER, array('Content-Type:application/json'));
            # Return response instead of printing.
            curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
            # Send request.
            $result = curl_exec($ch);

            $data = json_decode($result);
            $data = $data->data->taxonNameById;

            if(!$data){
                print_r($payload);
                echo $wfo;
                echo $result;
                continue;
            }


            switch ($data->role) {


                // simple case of an accepted name 
                // we just add the details
                case 'accepted':
                    $out_matrix[$wfo]['wfo'] = $wfo;
                    $out_matrix[$wfo]['wfo_name'] = $data->fullNameStringPlain;
                    $out_matrix[$wfo]['rank'] = $data->rank;
                    $out_matrix[$wfo]['role'] = $data->role;
                    $out_matrix[$wfo]['recorded_as'] = $wfo;

                    $out_matrix[$wfo]['family'] = '-'; // default to a hyphen
                    if($data->currentPreferredUsage->hasName->rank == 'family'){
                        // this is currently a family so that is the family it is in!
                        $out_matrix[$wfo]['family'] = $data->currentPreferredUsage->hasName->fullNameStringNoAuthorsPlain;
                    }else{
                        // we need to work up the path and find the family
                        foreach ($data->currentPreferredUsage->path as $anc) {
                            if($anc->hasName->rank == 'family'){
                                $out_matrix[$wfo]['family'] = $anc->hasName->fullNameStringNoAuthorsPlain;
                                break;
                            }
                        }
                    }
                   // print_r($out_matrix[$wfo]);
                    break;

                // more complex case of a synonym
                case 'synonym':

                    // this is a synonym so definitely shouldn't be in the matrix
                    $synonym = $out_matrix[$wfo];
                    unset($out_matrix[$wfo]);

                    // turn it into an accepted name for inclusion
                    $synonym['wfo'] = $data->currentPreferredUsage->hasName->id;
                    $synonym['recorded_as'] = $wfo;
                    $synonym['wfo_name'] = $data->currentPreferredUsage->hasName->fullNameStringPlain;
                    $synonym['rank'] = $data->currentPreferredUsage->hasName->rank;
                    $synonym['role'] = 'accepted';

                    $synonym['family'] = '-'; // default to a hyphen
                    if($data->currentPreferredUsage->hasName->rank == 'family'){
                        // this is currently a family so that is the family it is in!
                        $synonym['family'] = $data->currentPreferredUsage->hasName->fullNameStringNoAuthorsPlain;
                    }else{
                        // we need to work up the path and find the family
                        foreach ($data->currentPreferredUsage->path as $anc) {
                            if($anc->hasName->rank == 'family'){
                               $synonym['family'] = $anc->hasName->fullNameStringNoAuthorsPlain;
                               break;
                            }
                        }
                    }

                    // now where do we put it?

                    // do we already have the accepted name in the matrix?
                    if(isset($out_matrix[$synonym['wfo']])){
                        // there is already one there so we need to merge the data
                        // the nomenclatural stuff should be the same
                        $out_matrix[$synonym['wfo']]['recorded_as'] .= ",{$synonym['recorded_as']}";
                        $out_matrix[$synonym['wfo']]['WCVP_TDWG_2026'] .= ",{$synonym['WCVP_TDWG_2026']}";
                        $out_matrix[$synonym['wfo']]['GBIF_specimens_2026'] += $synonym['GBIF_specimens_2026'];
                    }else{
                        // easy if it isn't there
                        $out_matrix[$synonym['wfo']] = $synonym;
                    }

                    //print_r($out_matrix[$synonym['wfo']]);

                    break;

                case 'deprecated':
                case 'unplaced':
                    $out_matrix[$wfo]['wfo'] = $wfo;
                    $out_matrix[$wfo]['recorded_as'] = $wfo;
                    $out_matrix[$wfo]['wfo_name'] = $data->fullNameStringPlain;
                    $out_matrix[$wfo]['rank'] = $data->rank;
                    $out_matrix[$wfo]['role'] = $data->role;
                   // print_r($out_matrix[$wfo]);
                    break;

                default:
                    echo "WTF!";
                    print_r($data);
                    exit;
                    break;
            }
  
            usleep(0.10 * 1000000); // tenth of a second

        } // for matrix entries

        // work through the matrix again and write it out.

        // create a file to put stuff in
        $out = fopen($file_name, 'w');
        fputcsv($out, 
        array(
            'wfo_id',
            'wfo_name',
            'wfo_role',
            'wfo_rank',
            'wfo_family',
            'recorded_as_wfo',
            'GBIF_specimens_2026',
            'WCVP_TDWG_2026'
        ),
        escape: "\\");

        foreach ($out_matrix as $wfo => $values) {

                print_r($values);

                fputcsv($out, 
                        array(
                            $wfo,
                            $values['wfo_name'],
                            $values['role'],
                            $values['rank'],
                            $values['family'],
                            $values['recorded_as'],
                            $values['GBIF_specimens_2026'],
                            $values['WCVP_TDWG_2026']
                        ),
                        escape: "\\");  
  
        }

        echo "\t" . count($out_matrix);
        echo "\t$file_name";
        
        fclose($out);

} // for iso codes
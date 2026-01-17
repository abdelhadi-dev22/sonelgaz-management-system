<?php
// اتصال بقاعدة البيانات
$conn = new mysqli("localhost", "root", "", "sonelgaz");
if ($conn->connect_error) {
    die("Erreur de connexion: " . $conn->connect_error);
}

// ================== AJAX Départs ==================
if (isset($_GET['action']) && $_GET['action'] == "departs") {
    $id_source = intval($_GET['id_source']);
    $res = $conn->query("SELECT * FROM depart WHERE id_source=$id_source and nom_depart NOT LIKE '%RESERVE%'  ORDER BY nom_depart");
    echo "<option value=''>-- Choisir Départ --</option>";
    while ($d = $res->fetch_assoc()) {
        echo "<option value='{$d['id_depart']}'>{$d['nom_depart']}</option>";
    }
    exit;
}

// ================== AJAX Nombre abonnés ==================
if (isset($_GET['get_abonnes']) && isset($_GET['id_depart'])) {
    $id_depart = intval($_GET['id_depart']);
    $res = $conn->query("SELECT SUM(elec) AS total_abonnes FROM commune WHERE id_depart=$id_depart");
    $row = $res->fetch_assoc();
    echo $row['total_abonnes'] ?? 0;
    exit;
}

// ================== AJAX Localités ==================
if (isset($_GET['get_localites']) && isset($_GET['id_depart'])) {
    $id_depart = intval($_GET['id_depart']);
    $res = $conn->query("SELECT * FROM commune WHERE id_depart=$id_depart AND localite != '' ORDER BY localite");
    
    $localites = [];
    while ($row = $res->fetch_assoc()) {
        $localites[] = [
            'id' => $row['id_commune'],
            'localite' => $row['localite'],
            'elec' => $row['elec']
        ];
    }
    
    echo json_encode($localites);
    exit;
}

// ================== ENREGISTRER / MODIFIER ==================
if (isset($_POST['enregistrer'])) {
    $id_source = intval($_POST['source']);
    $id_depart = intval($_POST['depart']);

    $date_inter = $_POST['date_inter'];
    $date_ret = $_POST['date_ret'];
    $duree_minutes = 0;
    if ($date_inter && $date_ret) {
        $interval = (new DateTime($date_inter))->diff(new DateTime($date_ret));
        $duree_minutes = $interval->days * 24 * 60 + $interval->h * 60 + $interval->i;
    }

    $nbr_coupes = intval($_POST['nbr_coupes']);
    $entreprise = isset($_POST['entreprise']) ? 1 : 0;
    $moyens = isset($_POST['moyens']) ? 1 : 0;

    // Traitement des causes sélectionnées
    $cause_array = isset($_POST['cause']) ? $_POST['cause'] : [];
    $cause_autre = trim($_POST['cause_autre'] ?? '');
    $cause_text = implode(', ', $cause_array);
    if (!empty($cause_autre)) {
        $cause_text = !empty($cause_text) ? $cause_text . ', ' . $cause_autre : $cause_autre;
    }
    
    // جمع Localités المختارة
    $localites_array = [];
    if (isset($_POST['localites_checkbox'])) {
        foreach ($_POST['localites_checkbox'] as $localite_id) {
            $localite_info = $conn->query("SELECT localite FROM commune WHERE id_commune=" . intval($localite_id))->fetch_assoc();
            if ($localite_info) {
                $localites_array[] = $localite_info['localite'];
            }
        }
    }
    $localites_text = !empty($localites_array) ? implode(', ', $localites_array) : $_POST['localites_manuelle'];

    if (!empty($_POST['id_modif'])) {
        $id_incident = intval($_POST['id_modif']);
        
        $stmt = $conn->prepare("UPDATE incidents SET
            cd=?, id_source=?, id_depart=?, date_inter=?, date_ret=?, duree=?, siege=?, cause=?, localites=?, abonnes_spec=?, abonnes_imp=?, nbr_coupes=?, mesures=?, entreprise=?, moyens=?
            WHERE id=?");
        $stmt->bind_param("siississsssisiii",
            $_POST['cd'], $id_source, $id_depart, $date_inter, $date_ret, $duree_minutes,
            $_POST['siege'], $cause_text, $localites_text,
            $_POST['abonnes_spec'], $_POST['abonnes_imp'], $nbr_coupes, $_POST['mesures'],
            $entreprise, $moyens, $id_incident
        );
        
        if ($stmt->execute()) {
            $conn->query("DELETE FROM incident_localites WHERE id_incident=$id_incident");
            if (isset($_POST['localites_checkbox'])) {
                foreach ($_POST['localites_checkbox'] as $localite_id) {
                    $conn->query("INSERT INTO incident_localites (id_incident, id_commune) VALUES ($id_incident, " . intval($localite_id) . ")");
                }
            }
        }
    } else {
        $stmt = $conn->prepare("INSERT INTO incidents
            (cd, id_source, id_depart, date_inter, date_ret, duree, siege, cause, localites, abonnes_spec, abonnes_imp, nbr_coupes, mesures, entreprise, moyens)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param("siississsssisii",
            $_POST['cd'], $id_source, $id_depart, $date_inter, $date_ret, $duree_minutes,
            $_POST['siege'], $cause_text, $localites_text,
            $_POST['abonnes_spec'], $_POST['abonnes_imp'], $nbr_coupes, $_POST['mesures'],
            $entreprise, $moyens
        );
        
        if ($stmt->execute()) {
            $id_incident = $stmt->insert_id;
            if (isset($_POST['localites_checkbox'])) {
                foreach ($_POST['localites_checkbox'] as $localite_id) {
                    $conn->query("INSERT INTO incident_localites (id_incident, id_commune) VALUES ($id_incident, " . intval($localite_id) . ")");
                }
            }
        }
    }
    
    if ($stmt->affected_rows > 0 || $stmt->insert_id > 0) {
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
}

// ================== SUPPRIMER ==================
if (isset($_GET['supprimer'])) {
    $ids = explode(',', $_GET['supprimer']);
    foreach ($ids as $id) {
        $conn->query("DELETE FROM incidents WHERE id=" . intval($id));
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ================== EXPORTER EXCEL AVEC TABLEAU FORMATÉ ==================
if (isset($_GET['export']) && $_GET['export'] == 'excel') {
    // جلب البيانات - فقط السجلات المختارة إذا كانت هناك معلمات ids
    $where_condition = "";
    
    if (isset($_GET['ids']) && !empty($_GET['ids'])) {
        $ids_array = explode(',', $_GET['ids']);
        $ids_array = array_map('intval', $ids_array);
        $ids_list = implode(',', $ids_array);
        $where_condition = "WHERE i.id IN ($ids_list)";
    }
    
    $query = "SELECT i.*, s.nom_source, d.nom_depart
              FROM incidents i
              JOIN source s ON i.id_source = s.id_source
              JOIN depart d ON i.id_depart = d.id_depart
              $where_condition
              ORDER BY i.date_inter DESC, i.id DESC";
    
    $res = $conn->query($query);
    
    // تعيين نوع المحتوى لملف Excel مع تنسيق HTML
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="RAP_INC_ELEC_periode_du_' . date('d-m-Y') . '.xls"');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    // بدء HTML مع تنسيق Excel
    echo '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head>';
    echo '<meta charset="UTF-8">';
    echo '<meta name="ProgId" content="Excel.Sheet">';
    echo '<meta name="Generator" content="Microsoft Excel 11">';
    echo '<!--[if gte mso 9]>';
    echo '<xml>';
    echo '<x:ExcelWorkbook>';
    echo '<x:ExcelWorksheets>';
    echo '<x:ExcelWorksheet>';
    echo '<x:Name>INCIDENTS HTA</x:Name>';
    echo '<x:WorksheetOptions>';
    echo '<x:DisplayGridlines/>';
    echo '<x:DisplayOutlineHeaders/>';
    echo '<x:Print>';
    echo '<x:ValidPrinterInfo/>';
    echo '<x:HorizontalResolution>600</x:HorizontalResolution>';
    echo '<x:VerticalResolution>600</x:VerticalResolution>';
    echo '</x:Print>';
    echo '<x:Selected/>';
    echo '<x:ProtectContents>False</x:ProtectContents>';
    echo '<x:ProtectObjects>False</x:ProtectObjects>';
    echo '<x:ProtectScenarios>False</x:ProtectScenarios>';
    echo '</x:WorksheetOptions>';
    echo '</x:ExcelWorksheet>';
    echo '</x:ExcelWorksheets>';
    echo '<x:WindowHeight>9000</x:WindowHeight>';
    echo '<x:WindowWidth>13800</x:WindowWidth>';
    echo '<x:WindowTopX>240</x:WindowTopX>';
    echo '<x:WindowTopY>75</x:WindowTopY>';
    echo '<x:ProtectStructure>False</x:ProtectStructure>';
    echo '<x:ProtectWindows>False</x:ProtectWindows>';
    echo '</x:ExcelWorkbook>';
    echo '</xml>';
    echo '<![endif]-->';
    echo '<style>';
    echo 'body { font-family: Arial, sans-serif; margin: 0; padding: 20px; }';
    echo '.main-title { text-align: center; font-size: 18px; font-weight: bold; margin: 20px 0; color: #000000; line-height: 1.5; }';
    echo 'table { border-collapse: collapse; width: 100%; font-size: 11px; margin-top: 10px; }';
    echo 'th { background-color: #366092; color: white; font-weight: bold; text-align: center; padding: 8px 4px; border: 1px solid #FFFFFF; font-size: 11px; height: 40px; vertical-align: middle; }';
    echo 'td { padding: 6px 4px; border: 1px solid #CCCCCC; vertical-align: top; font-size: 11px; word-wrap: break-word; overflow-wrap: break-word; }';
    echo '.cd { width: 60px; text-align: center; vertical-align: middle; }';
    echo '.source { width: 90px; text-align: center; vertical-align: middle; }';
    echo '.depart { width: 110px; text-align: center; vertical-align: middle; }';
    echo '.date { width: 130px; text-align: center; vertical-align: middle; }';
    echo '.duree { width: 70px; text-align: center; vertical-align: middle; }';
    echo '.siege { width: 90px; text-align: center; vertical-align: middle; }';
    echo '.cause { width: 200px; text-align: left; }';
    echo '.localites { width: 200px; text-align: left; }';
    echo '.abonnes-spec { width: 130px; text-align: left; }';
    echo '.abonnes-imp { width: 130px; text-align: left; }';
    echo '.nbr-coupes { width: 110px; text-align: center; font-weight: bold; vertical-align: middle; }';
    echo '.mesures { width: 200px; text-align: left; }';
    echo '.entreprise { width: 90px; text-align: center; vertical-align: middle; }';
    echo '.moyens { width: 90px; text-align: center; vertical-align: middle; }';
    echo '.header-row { background-color: #366092; color: white; }';
    echo '.even-row { background-color: #F0F8FF; }';
    echo '.odd-row { background-color: #FFFFFF; }';
    echo '.total-row { background-color: #366092; color: white; font-weight: bold; font-size: 12px; }';
    echo '@page { margin: 0.5in; }';
    echo '</style>';
    echo '</head>';
    echo '<body>';
    
    // العنوان الرئيسي الكبير في الوسط
    echo '<div class="main-title">';
    echo 'Les incidents HTA des journées du ' . date('d/m/Y') . ' à ' . date('H:i');
    echo '</div>';
    
    // بدء الجدول الرئيسي - نفس الأعمدة مثل النموذج بدون Actions
    echo '<table>';
    
    // رؤوس الأعمدة - مكتوبة بشكل مفهوم وفي سطر واحد
    echo '<tr class="header-row">';
    echo '<th class="cd">CD</th>';
    echo '<th class="source">SOURCE</th>';
    echo '<th class="depart">DEPART</th>';
    echo '<th class="date">DATE ET HEURE DE L\'INTERRUPTION</th>';
    echo '<th class="date">DATE ET HEURE DE RETABLISSEMENT</th>';
    echo '<th class="duree">DUREE</th>';
    echo '<th class="siege">SIEGE</th>';
    echo '<th class="cause">CAUSE DE L\'INCIDENT</th>';
    echo '<th class="localites">LOCALITES QUARTIERS TOUCHES</th>';
    echo '<th class="abonnes-spec">Abonnés spéciaux : (chef lieu de wilaya, ministères, ambassades, hôpitaux , services de sécurité, stations de télédiffusion et de télécommunication, stations de pompage )</th>';
    echo '<th class="abonnes-imp">Abonnés important: complexes industriels, usines de production, chef-lieu de daïra ou chef-lieu des commune</th>';
    echo '<th class="nbr-coupes">NOMBRE D\'ABONNES COUPES</th>';
    echo '<th class="mesures">MESURES PRISES</th>';
    echo '<th class="entreprise">Par une entreprise</th>';
    echo '<th class="moyens">Par moyens propres</th>';
    echo '</tr>';
    
    // بيانات الجدول
    $row_num = 0;
    $total_coupes = 0;
    $total_incidents = 0;
    
    if ($res && $res->num_rows > 0) {
        while ($r = $res->fetch_assoc()) {
            $row_class = ($row_num % 2 == 0) ? 'even-row' : 'odd-row';
            
            // تنسيق التواريخ
            $date_inter = date("d/m/Y", strtotime($r['date_inter'])) . " à " . date("H", strtotime($r['date_inter'])) . "h" . date("i", strtotime($r['date_inter']));
            $date_ret = date("d/m/Y", strtotime($r['date_ret'])) . " à " . date("H", strtotime($r['date_ret'])) . "h" . date("i", strtotime($r['date_ret']));
            
            // معالجة النصوص الطويلة لكسر الأسطر
            $cause_text = $r['cause'] ?: '/';
            $localites_text = $r['localites'] ?: '/';
            $abonnes_spec_text = $r['abonnes_spec'] ?: '/';
            $abonnes_imp_text = $r['abonnes_imp'] ?: '/';
            $mesures_text = $r['mesures'] ?: '/';
            
            // تقليم النصوص الطويلة إذا لزم الأمر
            if (strlen($cause_text) > 150) {
                $cause_text = substr($cause_text, 0, 150) . '...';
            }
            if (strlen($localites_text) > 150) {
                $localites_text = substr($localites_text, 0, 150) . '...';
            }
            if (strlen($mesures_text) > 150) {
                $mesures_text = substr($mesures_text, 0, 150) . '...';
            }
            
            echo '<tr class="' . $row_class . '">';
            echo '<td class="cd">' . $r['cd'] . '</td>';
            echo '<td class="source">' . $r['nom_source'] . '</td>';
            echo '<td class="depart">' . $r['nom_depart'] . '</td>';
            echo '<td class="date">' . $date_inter . '</td>';
            echo '<td class="date">' . $date_ret . '</td>';
            echo '<td class="duree">' . $r['duree'] . 'mn</td>';
            echo '<td class="siege">' . ($r['siege'] ?: '/') . '</td>';
            echo '<td class="cause">' . $cause_text . '</td>';
            echo '<td class="localites">' . $localites_text . '</td>';
            echo '<td class="abonnes-spec">' . $abonnes_spec_text . '</td>';
            echo '<td class="abonnes-imp">' . $abonnes_imp_text . '</td>';
            echo '<td class="nbr-coupes">' . number_format($r['nbr_coupes'], 0, ',', ' ') . '</td>';
            echo '<td class="mesures">' . $mesures_text . '</td>';
            echo '<td class="entreprise">' . ($r['entreprise'] ? 'Oui' : 'Non') . '</td>';
            echo '<td class="moyens">' . ($r['moyens'] ? 'Oui' : 'Non') . '</td>';
            echo '</tr>';
            
            $row_num++;
            $total_coupes += $r['nbr_coupes'];
            $total_incidents++;
        }
    } else {
        echo '<tr><td colspan="15" style="text-align: center; padding: 20px; color: #666;">Aucun incident sélectionné</td></tr>';
    }
    
    // إجمالي عدد السجلات
    if ($total_incidents > 0) {
        echo '<tr class="total-row">';
        echo '<td colspan="11" style="text-align: right; font-weight: bold; padding: 10px;">';
        echo 'TOTAL:';
        echo '</td>';
        echo '<td style="font-weight: bold; text-align: center;">';
        echo number_format($total_coupes, 0, ',', ' ');
        echo '</td>';
        echo '<td colspan="3" style="text-align: center; font-weight: bold;">';
        echo $total_incidents . ' incident(s)';
        echo '</td>';
        echo '</tr>';
    }
    
    echo '</table>';
    
    // تذييل الصفحة
    echo '<div style="margin-top: 30px; font-size: 10px; color: #666; text-align: center;">';
    echo 'Document généré le: ' . date('d/m/Y à H:i:s') . ' | SONELGAZ - Direction de la Distribution';
    echo '</div>';
    
    echo '</body>';
    echo '</html>';
    exit;
}

// ================== MODIFIER FORMULAIRE ==================
$modif = null;
$selected_localites = [];
$cause_autre_value = '';
if (isset($_GET['modifier'])) {
    $id_mod = intval($_GET['modifier']);
    $modif = $conn->query("SELECT * FROM incidents WHERE id=$id_mod")->fetch_assoc();

    if ($modif) {
        $res = $conn->query("SELECT id_commune FROM incident_localites WHERE id_incident=$id_mod");
        while ($row = $res->fetch_assoc()) {
            $selected_localites[] = $row['id_commune'];
        }

        // Parse causes for editing
        $causes = [
            'Défaut câble MTS',
            'Boite d\'extrémité intérieur, déflecteur et équipement cellule',
            'Défaut transformateur',
            'Coupure programme',
            'Défaut ligne aérienne',
            'Défaut équipement de protection',
            'Autre (préciser ci-dessous)'
        ];
        $selected_causes = isset($modif['cause']) ? explode(', ', $modif['cause']) : [];
        foreach ($selected_causes as $cause) {
            if (!in_array($cause, $causes)) {
                $cause_autre_value = $cause;
                break;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Incidents HTA SONELGAZ</title>
    <style>
        body {
            font-family: "Segoe UI", Arial;
            background: #ffffff;
            padding: 20px;
            margin: 0;
            min-height: 100vh;
        }
        .container {
            background: #fff;
            padding: 25px;
            border-radius: 12px;
            max-width: 1300px;
            margin: 20px auto;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            border: 1px solid #e0e0e0;
        }
        h2 {
            text-align: center;
            background: linear-gradient(135deg, #003366 0%, #0057b7 100%);
            color: #fff;
            padding: 25px;
            border-radius: 10px;
            margin: -25px -25px 25px -25px;
            font-size: 28px;
            font-weight: 700;
            letter-spacing: 0.5px;
            border-bottom: 4px solid #ff8400;
            text-shadow: 1px 1px 2px rgba(0,0,0,0.2);
            font-family: 'Segoe UI', 'Helvetica Neue', Arial, sans-serif;
        }
        .form-vertical {
            display: flex;
            flex-direction: column;
            gap: 25px;
            max-width: 900px;
            margin: 0 auto;
            padding: 20px;
            background: #f8fafd;
            border-radius: 10px;
            border: 1px solid #e0e8ff;
        }
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .form-group label {
            font-weight: bold;
            color: #003366;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .form-group label:before {
            content: "▶";
            color: #ff8400;
            font-size: 12px;
        }
        .form-group input,
        .form-group select,
        .form-group textarea {
            padding: 14px;
            border: 2px solid #d0d0d0;
            border-radius: 8px;
            font-size: 15px;
            transition: all 0.3s;
            width: 100%;
            box-sizing: border-box;
            background: white;
        }
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            border-color: #ff8400;
            outline: none;
            box-shadow: 0 0 0 3px rgba(255, 132, 0, 0.2);
            background: #fffaf0;
        }
        textarea {
            min-height: 100px;
            resize: vertical;
            line-height: 1.5;
        }
        .checkbox-group {
            display: flex;
            gap: 40px;
            margin: 15px 0;
            padding: 15px;
            background: #f0f8ff;
            border-radius: 8px;
            border: 1px solid #d0e0ff;
        }
        .checkbox-item {
            display: flex;
            align-items: center;
            gap: 10px;
            flex: 1;
        }
        .checkbox-item input[type="checkbox"] {
            width: 20px;
            height: 20px;
            accent-color: #ff8400;
            cursor: pointer;
        }
        .checkbox-item label {
            cursor: pointer;
            font-weight: 500;
            color: #003366;
        }
        
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 14px 24px;
            border: none;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            text-decoration: none;
            text-align: center;
            min-width: 160px;
            height: 48px;
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
        }
        
        .btn:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 15px rgba(0,0,0,0.2);
        }
        
        .btn-submit {
            background: linear-gradient(135deg, #0057b7 0%, #003366 100%);
            color: white;
            border: 2px solid #0057b7;
        }
        
        .btn-submit:hover {
            background: linear-gradient(135deg, #003366 0%, #002a5c 100%);
            border-color: #003366;
        }
        
        .btn-modify {
            background: linear-gradient(135deg, #ff9500 0%, #ff8400 100%);
            color: white;
            border: 2px solid #ff9500;
        }
        
        .btn-modify:hover {
            background: linear-gradient(135deg, #ff8400 0%, #cc7700 100%);
            border-color: #ff8400;
        }
        
        .btn-delete {
            background: linear-gradient(135deg, #dc3545 0%, #c82333 100%);
            color: white;
            border: 2px solid #dc3545;
        }
        
        .btn-delete:hover {
            background: linear-gradient(135deg, #c82333 0%, #a71d2a 100%);
            border-color: #c82333;
        }
        
        .btn-export {
            background: linear-gradient(135deg, #28a745 0%, #1e7e34 100%);
            color: white;
            border: 2px solid #28a745;
        }
        
        .btn-export:hover {
            background: linear-gradient(135deg, #1e7e34 0%, #155d27 100%);
            border-color: #1e7e34;
        }
        
        .btn-group {
            display: flex;
            gap: 20px;
            margin: 30px 0;
            flex-wrap: wrap;
            justify-content: center;
        }
        
        .btn-group .btn {
            width: 180px;
            flex: 0 0 auto;
        }
        
        .btn-submit-main {
            background: linear-gradient(135deg, #0057b7 0%, #003366 100%);
            color: white;
            border: none;
            padding: 16px 35px;
            border-radius: 8px;
            font-size: 17px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s;
            margin: 25px auto;
            display: block;
            width: 250px;
            text-align: center;
            box-shadow: 0 6px 12px rgba(0, 87, 183, 0.3);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .btn-submit-main:hover {
            background: linear-gradient(135deg, #003366 0%, #002a5c 100%);
            transform: translateY(-3px);
            box-shadow: 0 8px 16px rgba(0, 87, 183, 0.4);
        }
        
        .localites-container { 
            max-height: 280px; 
            overflow-y: auto; 
            border: 2px solid #d0d0d0; 
            padding: 20px; 
            border-radius: 8px; 
            margin-top: 10px;
            background: white;
        }
        .localite-item { 
            display: flex; 
            align-items: center; 
            gap: 12px; 
            margin-bottom: 10px; 
            padding: 12px;
            border-radius: 6px;
            background: white;
            border: 1px solid #e0e0e0;
            transition: all 0.2s;
        }
        .localite-item:hover {
            background: #fff5e6;
            border-color: #ff8400;
            transform: translateX(5px);
        }
        .localite-checkbox {
            width: 20px;
            height: 20px;
            accent-color: #ff8400;
            cursor: pointer;
        }
        .localite-label {
            flex: 1;
            cursor: pointer;
            font-size: 14px;
            color: #333;
            font-weight: 500;
        }
        .localite-abonnes {
            color: #003366;
            font-weight: bold;
            font-size: 13px;
            background: #e6f2ff;
            padding: 6px 12px;
            border-radius: 15px;
            min-width: 90px;
            text-align: center;
            border: 2px solid #cce0ff;
        }
        .select-all-btn {
            background: #ff8400;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
            margin-bottom: 15px;
            transition: all 0.2s;
            font-weight: 600;
            display: inline-block;
            margin-right: 10px;
        }
        .select-all-btn:hover {
            background: #cc7700;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(255, 132, 0, 0.3);
        }
        .localites-summary {
            margin-top: 20px;
            padding: 20px;
            background: linear-gradient(135deg, #e6f2ff 0%, #d4e5ff 100%);
            border-radius: 8px;
            font-size: 14px;
            border-left: 5px solid #ff8400;
            line-height: 1.6;
        }
        .localites-summary strong {
            color: #003366;
            font-size: 15px;
        }
        .auto-note { 
            font-size: 13px; 
            color: #666; 
            margin-top: 10px;
            font-style: italic;
            padding: 12px;
            background: #f8f9fa;
            border-radius: 6px;
            border-left: 4px solid #28a745;
        }
        .date-group {
            display: flex;
            gap: 25px;
        }
        .date-group .form-group {
            flex: 1;
        }
        
        .table-excel-container {
            margin-top: 50px;
            overflow-x: auto;
            border-radius: 8px;
            border: 2px solid #003366;
            background-color: white;
            box-shadow: 0 6px 15px rgba(0, 51, 102, 0.15);
        }
        
        .excel-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 0;
            font-size: 13px;
            font-family: 'Segoe UI', 'Calibri', Arial, sans-serif;
            min-width: 1400px;
        }
        
        .excel-table th, 
        .excel-table td {
            border: 1px solid #c8c8c8;
            padding: 10px 8px;
            text-align: center;
            vertical-align: middle;
            line-height: 1.4;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            height: 40px;
        }
        
        .excel-table th {
            background: linear-gradient(to bottom, #003366 0%, #002a5c 100%);
            color: white;
            font-weight: 700;
            position: sticky;
            top: 0;
            z-index: 10;
            border-bottom: 3px solid #ff8400;
            text-transform: uppercase;
            font-size: 12px;
            letter-spacing: 0.05em;
        }
        
        .excel-table tbody tr:nth-child(even) {
            background-color: #f8fafd;
        }
        .excel-table tbody tr:nth-child(odd) {
            background-color: white;
        }
        
        .excel-table tbody tr:hover {
            background-color: #fff5e6 !important;
            cursor: default;
        }
        
        .excel-col-select { width: 60px; min-width: 60px; max-width: 60px; }
        .excel-col-small { width: 80px; min-width: 80px; max-width: 80px; }
        .excel-col-medium { width: 120px; min-width: 120px; max-width: 120px; }
        .excel-col-large { width: 160px; min-width: 160px; max-width: 160px; }
        .excel-col-xlarge { width: 200px; min-width: 200px; max-width: 200px; }
        
        .excel-table td:nth-child(9),
        .excel-table td:nth-child(10),
        .excel-table td:nth-child(14) {
            text-align: left;
            white-space: normal;
            line-height: 1.5;
            max-width: 200px;
        }
        
        .excel-table td:nth-child(13) {
            font-weight: bold;
            color: #003366;
            background-color: #f0f5ff;
            font-size: 14px;
        }
        
        .select-all-header {
            margin: 0 auto;
            width: 18px;
            height: 18px;
            cursor: pointer;
            display: block;
        }
        
        .select-row {
            width: 18px;
            height: 18px;
            cursor: pointer;
            margin: 0 auto;
            display: block;
            accent-color: #ff8400;
        }
        
        .status-yes {
            color: #28a745;
            font-weight: bold;
            background: #d4edda;
            padding: 4px 10px;
            border-radius: 4px;
            display: inline-block;
        }
        
        .status-no {
            color: #dc3545;
            font-weight: bold;
            background: #f8d7da;
            padding: 4px 10px;
            border-radius: 4px;
            display: inline-block;
        }
        
        .table-actions {
            display: flex;
            gap: 8px;
            justify-content: center;
        }
        
        .table-actions .btn {
            min-width: 60px;
            padding: 8px 12px;
            font-size: 12px;
            height: 32px;
            border-radius: 4px;
        }
        
        h3 {
            color: #003366;
            border-bottom: 3px solid #ff8400;
            padding-bottom: 12px;
            margin-top: 50px;
            font-size: 22px;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 15px;
            padding-left: 15px;
        }

        h3::before {
            content: "📊";
            font-size: 24px;
            color: #ff8400;
        }
        
        .table-info {
            background: linear-gradient(135deg, #e6f2ff 0%, #d4e5ff 100%);
            border: 2px solid #cce0ff;
            border-radius: 8px;
            padding: 20px 25px;
            margin: 20px 0;
            font-size: 14px;
            color: #003366;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 8px rgba(0, 51, 102, 0.1);
        }
        
        .table-info .total-count {
            font-weight: bold;
            font-size: 16px;
            color: #ff8400;
            background: white;
            padding: 8px 16px;
            border-radius: 6px;
            border: 2px solid #ff8400;
        }
        
        .sonelgaz-header {
            text-align: center;
            margin-bottom: 30px;
            padding: 20px;
            background: linear-gradient(135deg, #003366 0%, #0057b7 100%);
            color: white;
            border-radius: 10px;
            border-bottom: 5px solid #ff8400;
        }
        
        .sonelgaz-header h1 {
            margin: 0;
            font-size: 28px;
            font-weight: 700;
        }
        
        .sonelgaz-header .subtitle {
            font-size: 18px;
            color: #ffd700;
            margin-top: 10px;
            font-weight: 500;
        }
        
        .table-excel-container::-webkit-scrollbar {
            width: 12px;
            height: 12px;
        }
        
        .table-excel-container::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 6px;
        }
        
        .table-excel-container::-webkit-scrollbar-thumb {
            background: linear-gradient(to bottom, #ff8400 0%, #cc7700 100%);
            border-radius: 6px;
            border: 2px solid #f1f1f1;
        }

        .table-excel-container::-webkit-scrollbar-thumb:hover {
            background: linear-gradient(to bottom, #cc7700 0%, #a35f00 100%);
        }
        
        @media (max-width: 992px) {
            .container {
                padding: 20px;
                margin: 15px;
            }
            
            .form-vertical {
                padding: 15px;
            }
            
            .btn-group {
                gap: 15px;
            }
            
            .btn-group .btn {
                width: 150px;
            }
            
            .table-info {
                flex-direction: column;
                gap: 15px;
                text-align: center;
            }
        }
        
        @media (max-width: 768px) {
            body {
                padding: 10px;
            }
            
            .container {
                padding: 15px;
                margin: 10px;
                border-radius: 8px;
            }
            
            h2 {
                font-size: 20px;
                padding: 15px;
                margin: -15px -15px 20px -15px;
            }
            
            .date-group {
                flex-direction: column;
                gap: 20px;
            }
            
            .checkbox-group {
                flex-direction: column;
                gap: 15px;
            }
            
            .btn-group {
                flex-direction: column;
                align-items: center;
            }
            
            .btn-group .btn {
                width: 100%;
                max-width: 300px;
            }
            
            .btn-submit-main {
                width: 100%;
                max-width: 300px;
                padding: 14px 20px;
            }
            
            .table-actions {
                flex-direction: column;
                gap: 5px;
            }
            
            .table-actions .btn {
                width: 100%;
                min-width: 80px;
            }
            
            h3 {
                font-size: 18px;
                padding-left: 10px;
            }
        }
        
        @media print {
            body {
                background: white;
                padding: 0;
            }
            
            .container {
                box-shadow: none;
                border: none;
                padding: 10px;
                margin: 0;
            }
            
            .btn-group, 
            .btn-submit-main,
            .table-actions,
            .form-vertical {
                display: none !important;
            }
            
            h2 {
                break-inside: avoid;
                -webkit-print-color-adjust: exact;
            }
            
            .table-excel-container {
                border: 1px solid #000;
                box-shadow: none;
                break-inside: avoid;
            }
            
            .excel-table th {
                background: #003366 !important;
                color: white !important;
                -webkit-print-color-adjust: exact;
            }
            
            .excel-table td:nth-child(13) {
                background-color: #f0f5ff !important;
                -webkit-print-color-adjust: exact;
            }
            
            .excel-table tr:nth-child(even) {
                background-color: #f8fafd !important;
                -webkit-print-color-adjust: exact;
            }
        }
    </style>
    <script>
        function loadDeparts(id) {
            if (id == "") {
                document.getElementById("depart").innerHTML = "<option value=''>-- Choisir Départ --</option>";
                document.getElementById('nbr_coupes').value = '';
                document.getElementById('auto-note').innerHTML = '';
                document.getElementById('localites-container').innerHTML = '';
                document.getElementById('localites-summary').innerHTML = '';
                return;
            }
            
            fetch("?action=departs&id_source=" + id)
                .then(r => r.text())
                .then(d => {
                    document.getElementById("depart").innerHTML = d;
                    document.getElementById('nbr_coupes').value = '';
                    document.getElementById('auto-note').innerHTML = '';
                    document.getElementById('localites-container').innerHTML = '';
                    document.getElementById('localites-summary').innerHTML = '';
                });
        }

        function updateAbonnes() {
            const departSelect = document.getElementById('depart');
            const departId = departSelect.value;
            const departName = departSelect.options[departSelect.selectedIndex]?.text || '';
            
            if (!departId) {
                document.getElementById('nbr_coupes').value = '';
                document.getElementById('auto-note').innerHTML = '';
                document.getElementById('localites-container').innerHTML = '';
                document.getElementById('localites-summary').innerHTML = '';
                return;
            }
            
            fetch("?get_abonnes=1&id_depart=" + departId)
                .then(r => r.text())
                .then(data => {
                    const total = parseInt(data) || 0;
                    document.getElementById('nbr_coupes').value = total;
                    document.getElementById('auto-note').innerHTML = 
                        "<strong>✓ Auto-calculé:</strong> " + total.toLocaleString() + " abonnés pour <strong>" + departName + "</strong>. Modifiable si nécessaire.";
                    
                    loadLocalites(departId);
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('auto-note').innerHTML = "<strong>⚠ Erreur:</strong> Impossible de calculer automatiquement";
                });
        }

        function loadLocalites(departId) {
            fetch("?get_localites=1&id_depart=" + departId)
                .then(r => r.json())
                .then(data => {
                    const container = document.getElementById('localites-container');
                    const summary = document.getElementById('localites-summary');
                    
                    if (data.length === 0) {
                        container.innerHTML = '<div style="color:#666;text-align:center;padding:30px;font-style:italic;">Aucune localité disponible pour ce département</div>';
                        summary.innerHTML = '<em style="color:#666;">Aucune localité sélectionnée</em>';
                        return;
                    }
                    
                    let html = '';
                    let totalAbonnes = 0;
                    
                    html += `<div style="margin-bottom:15px;">`;
                    html += `<button type="button" class="select-all-btn" onclick="selectAllLocalites()">✓ Tout sélectionner</button>`;
                    html += `<button type="button" class="select-all-btn" onclick="deselectAllLocalites()" style="background:#666;">✗ Tout désélectionner</button>`;
                    html += `<span style="margin-left:15px;color:#003366;font-size:13px;"><strong>${data.length}</strong> localité(s) trouvée(s)</span>`;
                    html += `</div>`;
                    
                    data.forEach(item => {
                        const isSelected = <?php echo isset($modif) ? 'false' : 'false'; ?>;
                        html += `
                            <div class="localite-item">
                                <input type="checkbox" 
                                       name="localites_checkbox[]" 
                                       value="${item.id}" 
                                       id="localite_${item.id}"
                                       ${isSelected ? 'checked' : ''}
                                       onchange="updateLocalitesSummary()"
                                       class="localite-checkbox">
                                <label for="localite_${item.id}" class="localite-label">
                                    ${item.localite}
                                </label>
                                ${item.elec > 0 ? `<span class="localite-abonnes">${item.elec.toLocaleString()} abonnés</span>` : ''}
                            </div>
                        `;
                    });
                    
                    container.innerHTML = html;
                    updateLocalitesSummary();
                })
                .catch(error => {
                    console.error('Error loading localites:', error);
                    document.getElementById('localites-container').innerHTML = 
                        '<div style="color:red;padding:30px;text-align:center;font-weight:bold;">⚠ Erreur de chargement des localités</div>';
                });
        }

        function selectAllLocalites() {
            document.querySelectorAll('.localite-checkbox').forEach(cb => cb.checked = true);
            updateLocalitesSummary();
        }

        function deselectAllLocalites() {
            document.querySelectorAll('.localite-checkbox').forEach(cb => cb.checked = false);
            updateLocalitesSummary();
        }

        function updateLocalitesSummary() {
            const checkboxes = document.querySelectorAll('.localite-checkbox:checked');
            const summary = document.getElementById('localites-summary');
            
            if (checkboxes.length === 0) {
                summary.innerHTML = '<em style="color:#666;">Aucune localité sélectionnée</em>';
                document.getElementById('nbr_coupes').value = 0;
                return;
            }
            
            let selectedNames = [];
            let totalAbonnes = 0;
            
            checkboxes.forEach(cb => {
                const item = cb.closest('.localite-item');
                const localiteText = item.querySelector('.localite-label').textContent;
                const abonnesSpan = item.querySelector('.localite-abonnes');
                const abonnes = abonnesSpan ? parseInt(abonnesSpan.textContent.replace(/[^\d]/g, '')) : 0;
                
                selectedNames.push(localiteText);
                totalAbonnes += abonnes;
            });
            
            const displayText = selectedNames.join(', ');
            summary.innerHTML = `
                <strong>${checkboxes.length} localité(s) sélectionnée(s) • ${totalAbonnes.toLocaleString()} abonnés</strong><br><br>
                <div style="max-height: 80px; overflow-y: auto; padding: 10px; background: white; border-radius: 5px; border: 1px solid #d0e0ff;">
                ${displayText.length > 200 ? displayText.substring(0, 200) + '...' : displayText}
                </div>
            `;
            
            document.getElementById('nbr_coupes').value = totalAbonnes;
        }

        function toggleSelectAll(source) {
            const checkboxes = document.querySelectorAll('.select-row');
            checkboxes.forEach(checkbox => {
                checkbox.checked = source.checked;
            });
            updateSelectedCount();
        }

        function updateSelectedCount() {
            const selected = document.querySelectorAll('.select-row:checked');
            const countElement = document.getElementById('selected-count');
            if (countElement) {
                countElement.textContent = selected.length;
            }
        }

        function scrollToForm() {
            document.querySelector('h2').scrollIntoView({ behavior: 'smooth' });
        }

        function bulkModify() {
            const selected = document.querySelectorAll('.select-row:checked');
            if (selected.length === 0) {
                alert('Veuillez sélectionner au moins un incident à modifier.');
                return;
            }
            if (selected.length > 1) {
                alert('La modification en masse n\'est pas encore implémentée. Veuillez sélectionner un seul incident.');
                return;
            }
            const id = selected[0].value;
            window.location.href = '?modifier=' + id;
        }

        function bulkDelete() {
            const selected = document.querySelectorAll('.select-row:checked');
            if (selected.length === 0) {
                alert('Veuillez sélectionner au moins un incident à supprimer.');
                return;
            }
            if (!confirm('Êtes-vous sûr de vouloir supprimer ' + selected.length + ' incident(s) sélectionné(s) ?')) {
                return;
            }
            const ids = Array.from(selected).map(cb => cb.value).join(',');
            window.location.href = '?supprimer=' + ids;
        }

        function exportToExcel() {
            const selected = document.querySelectorAll('.select-row:checked');
            if (selected.length === 0) {
                alert('Veuillez sélectionner au moins un incident à exporter.');
                return;
            }
            
            const ids = Array.from(selected).map(cb => cb.value).join(',');
            window.location.href = '?export=excel&ids=' + ids;
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('depart').addEventListener('change', updateAbonnes);
            
            document.querySelectorAll('.select-row').forEach(cb => {
                cb.addEventListener('change', updateSelectedCount);
            });
            
            updateSelectedCount();
            
            <?php if(isset($modif) && $modif): ?>
            setTimeout(function() {
                updateAbonnes();
                <?php foreach($selected_localites as $localite_id): ?>
                const cb = document.getElementById('localite_<?php echo $localite_id; ?>');
                if (cb) cb.checked = true;
                <?php endforeach; ?>
                updateLocalitesSummary();
            }, 1000);
            <?php endif; ?>
        });
    </script>
</head>
<body>
<div class="container">
    <h2>📋 FORMULAIRE DES INCIDENTS HTA - SONELGAZ</h2>
    
    <form method="post" class="form-vertical">
        <input type="hidden" name="id_modif" value="<?= $modif['id'] ?? '' ?>">
        
        <div class="form-group">
            <label>Centre de Distribution (CD)</label>
            <input name="cd" value="<?= $modif['cd'] ?? 'SBA' ?>" required>
        </div>
        
        <div class="form-group">
            <label>Source</label>
            <select name="source" id="source" onchange="loadDeparts(this.value)" required>
                <option value="">-- Choisir Source --</option>
                <?php
                $sources=$conn->query("SELECT * FROM source ORDER BY nom_source");
                while($s=$sources->fetch_assoc()){
                    $selected = (isset($modif['id_source']) && $modif['id_source'] == $s['id_source']) ? 'selected' : '';
                    echo "<option value='{$s['id_source']}' $selected>{$s['nom_source']}</option>";
                }
                ?>
            </select>
        </div>
        
        <div class="form-group">
            <label>Départ</label>
            <select name="depart" id="depart" required>
                <option value="">-- Choisir Départ --</option>
                <?php
                if(isset($modif) && $modif){
                    $deps = $conn->query("SELECT * FROM depart WHERE id_source=".$modif['id_source']);
                    while($d = $deps->fetch_assoc()){
                        $selected = ($modif['id_depart'] ?? 0) == $d['id_depart'] ? 'selected' : '';
                        echo "<option value='{$d['id_depart']}' $selected>{$d['nom_depart']}</option>";
                    }
                }
                ?>
            </select>
        </div>

        <div class="form-group">
            <label>Localités / Quartiers touchés</label>
            <div id="localites-container" class="localites-container">
                <!-- سيتم ملؤه تلقائياً بالـ Localités -->
            </div>
            <div id="localites-summary" class="localites-summary"></div>
            <textarea name="localites_manuelle" placeholder="Localités supplémentaires (manuel)..." style="margin-top:15px; font-size:14px;"><?= $modif['localites'] ?? '' ?></textarea>
        </div>

        <div class="date-group">
            <div class="form-group">
                <label>Date et Heure d'interruption</label>
                <input type="datetime-local" name="date_inter" value="<?= isset($modif['date_inter']) ? date('Y-m-d\TH:i', strtotime($modif['date_inter'])) : '' ?>" required>
            </div>
            
            <div class="form-group">
                <label>Date et Heure de rétablissement</label>
                <input type="datetime-local" name="date_ret" value="<?= isset($modif['date_ret']) ? date('Y-m-d\TH:i', strtotime($modif['date_ret'])) : '' ?>" required>
            </div>
        </div>
        
        <div class="form-group">
            <label>Siège</label>
            <input name="siege" value="<?= $modif['siege'] ?? '' ?>">
        </div>
        
        <div class="date-group">
            <div class="form-group">
                <label>Abonnés spéciaux</label>
                <input name="abonnes_spec" value="<?= $modif['abonnes_spec'] ?? '' ?>">
            </div>
            
            <div class="form-group">
                <label>Abonnés importants</label>
                <input name="abonnes_imp" value="<?= $modif['abonnes_imp'] ?? '' ?>">
            </div>
        </div>
        
        <div class="form-group">
            <label>Nombre d'abonnés coupés</label>
            <input name="nbr_coupes" type="number" id="nbr_coupes" value="<?= $modif['nbr_coupes'] ?? '' ?>" required>
            <div id="auto-note" class="auto-note"></div>
        </div>
        
        <div class="form-group">
            <label>Cause de l'incident</label>
            <div class="checkbox-group" style="display: flex; flex-direction: row; flex-wrap: wrap; gap: 15px; padding: 20px; background: #f0f8ff; border: 1px solid #d0e0ff; border-radius: 8px;">
                <?php
                $causes = [
                    'Défaut câble MTS',
                    'Boite d\'extrémité intérieur, déflecteur et équipement cellule',
                    'boite d extremite extereure defectueuse',
                    'pont detach ou mal serre ',
                    'defaut de deflecteur ',
                    'claquage d isolateur',
                    'pollution / posssiere / humidite',
                    'surtension (foudre , manoeuvre)',
                    'contact vegetation (branches)',
                    'corrosion des connexions',
                    'Mauvais serrage mecanique ',
                    'vieillisement du materiel',
                    'intrusion d animaux',
                    'erreur de manoeuvre',
                    
                ];

                $selected_causes = isset($modif['cause']) ? explode(', ', $modif['cause']) : [];

                foreach ($causes as $cause) {
                    $checked = in_array($cause, $selected_causes) ? 'checked' : '';
                    $id = 'cause_' . md5($cause);
                    echo "<div class='checkbox-item' style='width: 48%; margin-bottom: 10px;'>";
                    echo "<input type='checkbox' name='cause[]' value='$cause' id='$id' $checked>";
                    echo "<label for='$id' style='font-weight: 500; color: #003366;'>$cause</label>";
                    echo "</div>";
                }
                ?>
            </div>
            <textarea name="cause_autre" placeholder="Cause supplémentaire (si autre)..." style="margin-top: 15px; font-size: 14px; min-height: 60px;"><?= isset($modif['cause']) && !in_array($modif['cause'], $causes) ? $modif['cause'] : '' ?></textarea>
        </div>

         <div class="form-group">
            <label>Cause de l'incident</label>
            <textarea name="Cause de l'incident" placeholder="Décrire les mesures prises..."><?= $modif['Cause de lincident'] ?? '' ?></textarea>
        </div>

        <div class="form-group">
            <label>Mesures prises</label>
            <textarea name="mesures" placeholder="Décrire les mesures prises..."><?= $modif['mesures'] ?? '' ?></textarea>
        </div>
        
        <div class="checkbox-group">
            <div class="checkbox-item">
                <input type="checkbox" name="entreprise" id="entreprise" <?= (isset($modif['entreprise']) && $modif['entreprise']) ? 'checked' : '' ?>>
                <label for="entreprise">Intervention par une entreprise ?</label>
            </div>
            <div class="checkbox-item">
                <input type="checkbox" name="moyens" id="moyens" <?= (isset($modif['moyens']) && $modif['moyens']) ? 'checked' : '' ?>>
                <label for="moyens">Intervention par moyens propres ?</label>
            </div>
        </div>
        
        <button type="submit" name="enregistrer" class="btn-submit-main"> ENREGISTRER L'INCIDENT</button>
    </form>

    <h3> LISTE DES INCIDENTS ENREGISTRÉS</h3>
    
    <div class="table-info">
        <div>Total d'incidents dans la base: <span class="total-count"><?php 
            $count_res = $conn->query("SELECT COUNT(*) as total FROM incidents");
            echo $count_res->fetch_assoc()['total']; 
        ?></span></div>
        <div>Incidents sélectionnés: <span class="total-count" id="selected-count">0</span></div>
    </div>

    <div class="btn-group">
        <button onclick="scrollToForm()" class="btn btn-submit">Ajouter</button>
        <button onclick="bulkModify()" class="btn btn-modify"> Modifier</button>
        <button onclick="bulkDelete()" class="btn btn-delete"> Supprimer</button>
        <button onclick="exportToExcel()" class="btn btn-export"> Exporter Excel</button>
    </div>
    
    <div class="table-excel-container">
        <table class="excel-table">
            <thead>
                <tr>
                    <th class="excel-col-select"><input type="checkbox" onclick="toggleSelectAll(this)" class="select-all-header" title="Tout sélectionner"></th>
                    <th class="excel-col-small">CD</th>
                    <th class="excel-col-medium">SOURCE</th>
                    <th class="excel-col-medium">DÉPART</th>
                    <th class="excel-col-large">DATE INTERRUPTION</th>
                    <th class="excel-col-large">DATE RÉTABLISSEMENT</th>
                    <th class="excel-col-small">DURÉE</th>
                    <th class="excel-col-medium">SIÈGE</th>
                    <th class="excel-col-xlarge">CAUSE</th>
                    <th class="excel-col-xlarge">LOCALITÉS</th>
                    <th class="excel-col-medium">AB. SPÉCIAUX</th>
                    <th class="excel-col-medium">AB. IMPORTANTS</th>
                    <th class="excel-col-medium">NBR COUPES</th>
                    <th class="excel-col-xlarge">MESURES</th>
                    <th class="excel-col-small">ENTREPRISE</th>
                    <th class="excel-col-small">MOYENS</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $res = $conn->query("SELECT i.*, s.nom_source, d.nom_depart
                                     FROM incidents i
                                     JOIN source s ON i.id_source = s.id_source
                                     JOIN depart d ON i.id_depart = d.id_depart
                                     ORDER BY i.date_inter DESC, i.id DESC");
                
                $total_incidents = 0;
                $total_coupes = 0;
                
                while ($r = $res->fetch_assoc()) {
                    $total_incidents++;
                    $total_coupes += $r['nbr_coupes'];
                    $row_class = ($total_incidents % 2 == 0) ? 'even-row' : 'odd-row';
                    
                    echo "<tr class='$row_class'>";
                    echo "<td class='excel-col-select'><input type='checkbox' class='select-row' value='{$r['id']}' onchange='updateSelectedCount()'></td>";
                    echo "<td class='excel-col-small'>{$r['cd']}</td>";
                    echo "<td class='excel-col-medium'>{$r['nom_source']}</td>";
                    echo "<td class='excel-col-medium'>{$r['nom_depart']}</td>";
                    
                    $date_inter = date("d/m/Y à H\hi", strtotime($r['date_inter']));
                    $date_ret = date("d/m/Y à H\hi", strtotime($r['date_ret']));
                    
                    echo "<td class='excel-col-large'>{$date_inter}</td>";
                    echo "<td class='excel-col-large'>{$date_ret}</td>";
                    echo "<td class='excel-col-small'>{$r['duree']}mn</td>";
                    echo "<td class='excel-col-medium'>" . ($r['siege'] ?: '/') . "</td>";
                    echo "<td class='excel-col-xlarge' style='text-align:left;'>" . ($r['cause'] ? substr($r['cause'], 0, 120) . (strlen($r['cause']) > 120 ? '...' : '') : '-') . "</td>";
                    echo "<td class='excel-col-xlarge' style='text-align:left;font-size:11px;'>" . ($r['localites'] ? substr($r['localites'], 0, 150) . (strlen($r['localites']) > 150 ? '...' : '') : '-') . "</td>";
                    echo "<td class='excel-col-medium'>" . ($r['abonnes_spec'] ?: '/') . "</td>";
                    echo "<td class='excel-col-medium'>" . ($r['abonnes_imp'] ?: '/') . "</td>";
                    echo "<td class='excel-col-medium' style='font-weight:bold;color:#003366;'>" . number_format($r['nbr_coupes'], 0, ',', ' ') . "</td>";
                    echo "<td class='excel-col-xlarge' style='text-align:left;'>" . ($r['mesures'] ? substr($r['mesures'], 0, 120) . (strlen($r['mesures']) > 120 ? '...' : '') : '-') . "</td>";
                    echo "<td class='excel-col-small'>" . ($r['entreprise'] ? '<span class="status-yes">Oui</span>' : '<span class="status-no">Non</span>') . "</td>";
                    echo "<td class='excel-col-small'>" . ($r['moyens'] ? '<span class="status-yes">Oui</span>' : '<span class="status-no">Non</span>') . "</td>";
                    echo "</tr>";
                }
                ?>
            </tbody>
        </table>
    </div>
    
    <?php if ($total_incidents > 0): ?>
    <div class="table-info" style="margin-top: 20px; background: linear-gradient(135deg, #fff5e6 0%, #ffe8cc 100%); border-color: #ff8400;">
        <div><strong>RÉSUMÉ GLOBAL:</strong> <?= $total_incidents ?> incident(s) enregistré(s)</div>
        <div><strong>TOTAL ABONNÉS COUPÉS:</strong> <span style="color:#003366;font-weight:bold;"><?= number_format($total_coupes, 0, ',', ' ') ?></span></div>
    </div>
    <?php endif; ?>
</div>
</body>
</html>
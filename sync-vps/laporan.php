<?php
declare(strict_types=1);

const REKAP = 'Rekap kelas';
const BERANDA = 'Beranda';
const BATAS_BARIS = 160;
const KOLOM_KELAS = [
    'Nama siswa','NIS','Nilai mapel kosong','Deskripsi mapel kosong','Catatan wali kelas',
    'Absensi','Nilai kokurikuler (subdimensi)','Deskripsi kokurikuler','Mapel belum dipetakan',
];
const KOLOM_MAPEL = ['Mapel yang perlu dicek','Peserta','Nilai kosong','Deskripsi kosong','Belum dipetakan'];

function namaMapel(string $nama): string
{
    return match ($nama) {
        'Matematika (Umum)' => 'Matematika',
        'Ilmu Pengetahuan Alam (IPA)' => 'Ilmu Pengetahuan Alam',
        'Ilmu Pengetahuan Sosial (IPS)' => 'Ilmu Pengetahuan Sosial',
        'Pendidikan Agama Katholik dan Budi Pekerti' => 'Pendidikan Agama Katolik dan Budi Pekerti',
        default => $nama,
    };
}

function olahAudit(array $audit): array
{
    $grades = [];
    foreach ($audit['grades'] as $g) {
        $grades[$g['siswa_id']][] = $g;
    }
    $byClass = [];
    foreach ($audit['students'] as $s) {
        $byClass[$s['kelas_id']][] = $s;
    }
    $result = [];
    foreach ($audit['classes'] as $c) {
        $subjects = $rows = $warnings = [];
        $total = array_fill(0, 10, 0);
        foreach ($byClass[$c['kelas_id']] ?? [] as $s) {
            $scores = $desks = $unmapped = [];
            if (empty($grades[$s['siswa_id']])) {
                throw new RuntimeException("Pembelajaran belum tersedia untuk anggota rombel {$c['kelas']}.");
            }
            foreach ($grades[$s['siswa_id']] ?? [] as $g) {
                if ($g['kelas_id'] !== $c['kelas_id']) {
                    throw new RuntimeException('Siswa tercatat di lebih dari satu rombel reguler.');
                }
                $mapel = namaMapel($g['mapel']);
                $missingScore = $g['ada_nilai'] !== 't';
                $missingDesk = $g['ada_deskripsi'] !== 't';
                $missingMap = $g['mapped'] !== 't';
                $key = $g['mapel_id'];
                $subjects[$key] ??= [$mapel, 0, 0, 0, 0];
                ++$subjects[$key][1];
                $subjects[$key][2] += (int) $missingScore;
                $subjects[$key][3] += (int) $missingDesk;
                $subjects[$key][4] += (int) $missingMap;
                if ($missingMap) {
                    $missing = implode(' dan ', array_filter([
                        $missingScore ? 'nilai' : '', $missingDesk ? 'deskripsi' : '',
                    ]));
                    $unmapped[] = $mapel . ($missing ? " ($missing kosong)" : '');
                } else {
                    if ($missingScore) $scores[] = $mapel;
                    if ($missingDesk) $desks[] = $mapel;
                }
            }
            $koBlank = $s['ko_bisa_digenerate'] !== 't';
            $noTarget = (int) $s['ko_target'] === 0;
            $koPartial = !$koBlank && ($noTarget || (int) $s['ko_dinilai'] < (int) $s['ko_target']);
            $koDesk = $s['ko_deskripsi'] !== 't';
            $miss = [
                count($scores),count($desks),(int) ($s['catatan'] !== 'Lengkap'),(int) ($s['absensi'] !== 'Lengkap'),
                (int) $koBlank,(int) $koPartial,(int) $koDesk,count($unmapped),
            ];
            $total[0]++;
            $total[1] += (int) (array_sum($miss)>0);
            foreach ($miss as $i => $n) $total[$i+2] += $n;
            $ko = ($koBlank ? 'Belum' : ($noTarget ? 'Target belum tersedia' : ($koPartial ? 'Sebagian' : 'Lengkap')))
                . ' (' . $s['ko_dinilai'] . '/' . $s['ko_target'] . ')';
            $rows[] = [$s['siswa'],(string) ($s['nis'] ?? ''),implode('; ',$scores) ?: '—',
                implode('; ',$desks) ?: '—',$s['catatan'],$s['absensi'],$ko,
                $koDesk ? 'Belum tersimpan' : 'Tersimpan',implode('; ',$unmapped) ?: '—'];
            $warnings[] = [false,false,$miss[0]>0,$miss[1]>0,$miss[2]>0,$miss[3]>0,$koBlank||$koPartial,$koDesk,$miss[7]>0];
        }
        $subjects = array_values(array_filter($subjects, static fn($r)=>$r[2]+$r[3]+$r[4]>0));
        usort($subjects, static fn($a,$b)=>($b[2]<=>$a[2]) ?: ($b[3]<=>$a[3]) ?: strnatcasecmp($a[0],$b[0]));
        if (isset($result[$c['kelas']]) || !preg_match('/^(VII|VIII|IX)\.\d+$/D',$c['kelas']) || !$rows) {
            throw new RuntimeException('Nama rombel ganda, memakai pola lain, atau jumlah siswa kosong.');
        }
        $result[$c['kelas']] = ['wali'=>$c['wali'] ?? '','totals'=>$total,'subjects'=>$subjects,'rows'=>$rows,'warnings'=>$warnings];
    }
    if (array_sum(array_map(static fn($r)=>$r['totals'][0],$result)) !== count($audit['students'])) {
        throw new RuntimeException('Jumlah siswa tidak lolos rekonsiliasi kelas.');
    }
    return $result;
}

function isiBaris(array $row, int $width): array
{
    return array_slice(array_pad(array_map(static fn($x)=>$x ?? '',$row),$width,''),0,$width);
}

function kosong(?array $row): bool
{
    return !array_filter($row ?? [], static fn($x)=>$x !== '' && $x !== null);
}

function nilaiSel(string|int $v): array
{
    if ($v === '') return [];
    return ['userEnteredValue'=>is_int($v) ? ['numberValue'=>$v] : ['stringValue'=>$v]];
}

function warna(string $hex): array
{
    return array_combine(['red','green','blue'],array_map(static fn($hex)=>hexdec($hex)/255,str_split($hex,2)));
}

function gaya(string $fill = 'FFFFFF', bool $header = false): array
{
    return [
        'backgroundColor'=>warna($fill), 'verticalAlignment'=>'MIDDLE', 'wrapStrategy'=>'WRAP',
        'horizontalAlignment'=>$header ? 'CENTER' : 'LEFT',
        'textFormat'=>['fontFamily'=>'Arial','fontSize'=>10,'bold'=>$header,
            'foregroundColor'=>warna($header ? 'FFFFFF' : '202D38')],
    ];
}

function rentang(int $id,int $row,int $col,array $vals,?array $formats=null): array
{
    $result=[];
    foreach ($vals as $r=>$rowVals) {
        $cells=[];
        foreach ($rowVals as $c=>$v) {
            $cell=nilaiSel($v);
            if (isset($formats[$r][$c])) $cell['userEnteredFormat']=$formats[$r][$c];
            $cells[]=$cell;
        }
        $result[]=['values'=>$cells];
    }
    return ['updateCells'=>[
        'range'=>['sheetId'=>$id,'startRowIndex'=>$row-1,'endRowIndex'=>$row-1+count($vals),
            'startColumnIndex'=>$col-1,'endColumnIndex'=>$col-1+count($vals[0])],
        'rows'=>$result,
        'fields'=>$formats===null ? 'userEnteredValue' : 'userEnteredValue,userEnteredFormat',
    ]];
}

function ukuranBaris(int $id,int $start,int $end,int $px): array
{
    return ['updateDimensionProperties'=>[
        'range'=>['sheetId'=>$id,'dimension'=>'ROWS','startIndex'=>$start-1,'endIndex'=>$end],
        'properties'=>['pixelSize'=>$px],'fields'=>'pixelSize',
    ]];
}

function rencanaKelas(string $name,array $report,array $old,array $tab,string $period): array
{
    if (($old[1][0] ?? '') !== "Kelas $name") {
        throw new RuntimeException("Identitas tab $name berbeda dari laporan kesiapan.");
    }
    $matches = [];
    foreach ($old as $i=>$r) {
        if (isiBaris($r,9)===KOLOM_KELAS) $matches[]=$i+1;
    }
    if (count($matches)!==1 || $matches[0]<8) {
        throw new RuntimeException("Header daftar siswa di tab $name tidak cocok.");
    }
    $oldStart=$matches[0];
    $oldEnd=$oldStart;
    while ($oldEnd<count($old) && !kosong($old[$oldEnd] ?? [])) {
        if (!is_string($old[$oldEnd][0] ?? null) || ($old[$oldEnd][2] ?? '') === '') {
            throw new RuntimeException("Akhir daftar siswa di tab $name perlu diperiksa.");
        }
        ++$oldEnd;
    }
    if (($old[4][0] ?? '') !== KOLOM_MAPEL[0]
        && ($old[4][0] ?? '') !== 'Seluruh nilai dan deskripsi mapel yang dipetakan sudah terisi.') {
        throw new RuntimeException("Header ringkasan mapel di tab $name tidak cocok.");
    }
    $start=max($oldStart, count($report['subjects'])+7);
    $end=$start+count($report['rows']);
    $stop=max($end,$oldEnd);
    if ($end>BATAS_BARIS || $end>($tab['gridProperties']['rowCount'] ?? 0)) {
        throw new RuntimeException("Ukuran daftar siswa di tab $name melebihi ruang laporan.");
    }
    for ($i=$oldEnd; $i<$end; $i++) {
        if (!kosong($old[$i] ?? [])) {
            throw new RuntimeException("Tab $name memiliki isi lain di bawah daftar siswa. Pindahkan isi itu sebelum sinkron.");
        }
    }
    $block=array_fill(0,$stop-4,array_fill(0,9,''));
    $styles=array_fill(0,$stop-4,array_fill(0,9,gaya()));
    $heights=array_fill(0,$stop-4,24);
    if ($report['subjects']) {
        $block[0]=isiBaris(KOLOM_MAPEL,9);
        for($c=0;$c<5;$c++)$styles[0][$c]=gaya('19344B',true);
        $heights[0]=38;
        foreach($report['subjects'] as $i=>$r){
            $block[$i+1]=isiBaris($r,9);
            $heights[$i+1]=mb_strlen($r[0])>38 ? 34 : 24;
            for($c=0;$c<5;$c++)$styles[$i+1][$c]=gaya($i%2 ? 'F1F5F8' : 'FFFFFF');
        }
    } else {
        $block[0][0]='Seluruh nilai dan deskripsi mapel yang dipetakan sudah terisi.';
        $styles[0][0]['wrapStrategy']='OVERFLOW_CELL';
    }
    $block[$start-5]=KOLOM_KELAS;
    $styles[$start-5]=array_fill(0,9,gaya('19344B',true));
    $heights[$start-5]=38;
    $limits=[34,9,37,37,18,18,18,20,38];
    foreach($report['rows'] as $i=>$r){
        $offset=$start-4+$i;
        $block[$offset]=$r;
        $lines=1;
        foreach($r as $j=>$v){
            $styles[$offset][$j]=gaya($report['warnings'][$i][$j] ? 'FFF2DD' : ($i%2 ? 'F1F5F8' : 'FFFFFF'));
            $lines=max($lines,(int) ceil(mb_strlen((string)$v)/$limits[$j]));
        }
        $heights[$offset]=max(24,$lines*17+8);
    }
    $id=$tab['sheetId'];
    $changed=false;
    foreach($block as $i=>$r)if($r!==isiBaris($old[$i+4] ?? [],9)){$changed=true;break;}
    $requests=[];
    if($changed){
        $requests[]=rentang($id,5,1,$block,$styles);
        for($i=0;$i<count($heights);){
            $j=$i+1;
            while($j<count($heights)&&$heights[$j]===$heights[$i])$j++;
            $requests[]=ukuranBaris($id,$i+5,$j+4,$heights[$i]);
            $i=$j;
        }
        $freeze=min($start,12);
        if(($tab['gridProperties']['frozenRowCount'] ?? 0)!==$freeze && $start!==$oldStart){
            $requests[]=['updateSheetProperties'=>['properties'=>['sheetId'=>$id,'gridProperties'=>['frozenRowCount'=>$freeze]],
                'fields'=>'gridProperties.frozenRowCount']];
        }
    }
    $caption='Wali kelas ' . ($report['wali'] ?: 'belum terdaftar') . " · $period · {$report['totals'][0]} siswa";
    if(($old[2][0] ?? '')!==$caption)$requests[]=rentang($id,3,1,[[$caption]]);
    return $requests;
}

function daftarTab(array $metadata, array $reports): array
{
    $map=[];
    foreach($metadata['sheets'] ?? [] as $s){
        $tab=$s['properties'] ?? [];
        $map[$tab['title'] ?? '']=$tab;
    }
    $classes=array_filter(array_keys($map),static fn($x)=>preg_match('/^(VII|VIII|IX)\.\d+$/D',$x));
    if (count($classes)!==count($reports) || array_diff($classes,array_keys($reports))
        || !isset($map[REKAP],$map[BERANDA])) {
        throw new RuntimeException('Daftar tab kelas atau Beranda berbeda dari database VPS.');
    }
    return $map;
}

function rentangBaca(array $reports): array
{
    $ranges=[BERANDA=>'A1:H21',REKAP=>'A1:L'.(count($reports)+16)];
    foreach(array_keys($reports) as $name)$ranges[$name]='A1:I'.BATAS_BARIS;
    return $ranges;
}

function rencanakan(array $tabs,array $existing,array $reports,string $semester,string $period,string $clock): array
{
    $summary=$existing[REKAP];
    $home=$existing[BERANDA];
    $totalRow=count($reports)+6;
    $summaryCaption=$summary[2][0] ?? '';
    $homeStatus=$home[19][0] ?? '';
    if (!str_contains($summaryCaption,"Semester $semester ")
        || ($summary[4][0] ?? '')!=='Kelas' || ($summary[4][3] ?? '')!=='Siswa perlu cek'
        || ($summary[$totalRow-1][0] ?? '')!=='Total'
        || ($home[1][0] ?? '')!=='Kesiapan Cetak Rapor'
        || ($homeStatus!=='' && !str_starts_with($homeStatus,'Sinkron terakhir dari VPS: '))) {
        throw new RuntimeException('Semester, struktur rekap, atau sel status Beranda berbeda dari template laporan.');
    }
    $totals=array_fill(0,10,0);
    $summaryData=[];
    $requests=[];
    $seen=[];
    for($i=5;$i<$totalRow-1;$i++){
        $name=$summary[$i][0] ?? '';
        if(!isset($reports[$name]) || isset($seen[$name]))throw new RuntimeException('Daftar kelas di rekap berubah.');
        $seen[$name]=true;
        $r=$reports[$name];
        $summaryData[]=[$name,$r['wali'],...$r['totals']];
        foreach($r['totals'] as $column=>$n)$totals[$column]+=$n;
        array_push($requests,...rencanaKelas($name,$r,$existing[$name],$tabs[$name],$period));
    }
    $summaryData[]=['Total','',...$totals];
    $summaryOld=array_map(static fn($r)=>isiBaris($r,12),array_slice($summary,5,count($summaryData)));
    $rid=$tabs[REKAP]['sheetId'];
    if($summaryOld!==$summaryData)$requests[]=rentang($rid,6,1,$summaryData);
    $requests[]=rentang($rid,3,1,[["Semester $semester · $period · VPS diperiksa $clock WIB"]]);
    foreach($summary as $i=>$r){
        $line=$r[0] ?? '';
        if(!is_string($line))continue;
        if(str_starts_with($line,'Sumber data: salinan database e-Rapor SMP lokal,')){
            $requests[]=rentang($rid,$i+1,1,[["Sumber data: database e-Rapor SMP pada VPS, rombel reguler semester $semester."]]);
        }
        if(str_starts_with($line,'Pemetaan Koding dan Kecerdasan Artifisial kelas VIII diperbarui berdasarkan konfirmasi operator.')){
            $requests[]=rentang($rid,$i+1,1,[['']]);
        }
    }
    $requests[]=rentang($tabs[BERANDA]['sheetId'],20,1,[["Sinkron terakhir dari VPS: $clock WIB"]]);
    return ['requests'=>$requests,'totals'=>$totals];
}

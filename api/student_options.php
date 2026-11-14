<?php
function allowedStudentPrograms(): array
{
    return [
        'BEED',
        'BIT-Automotive',
        'BIT-Computer',
        'BIT-Electronics',
        'BSED-Mathematics',
        'BSFI',
        'BSHM',
        'BSIE',
        'BSIT',
        'BTLEd-HE'
    ];
}

function allowedStudentYearLevels(): array
{
    return ['1', '2', '3', '4'];
}

function allowedStudentSections(): array
{
    return ['A', 'B', 'C', 'D', 'E'];
}

function allowedStudentShifts(): array
{
    return ['Day', 'Night'];
}
?>

<?php

session_start();

header(
    'Content-Type: application/json; charset=utf-8'
);

require_once __DIR__ . '/../db_connect.php';


if (!isset($_SESSION['student_id'])) {

    echo json_encode([
        'success' => false,
        'message' => 'Student is not logged in.'
    ]);

    exit;
}


$studentId =
    trim(
        (string)$_SESSION['student_id']
    );


try {

    $students =
        $conn->selectCollection(
            'students'
        );


    $student =
        $students->findOne([

            '$or' => [

                [
                    'student_id' =>
                        $studentId
                ],

                [
                    'studentId' =>
                        $studentId
                ],

                [
                    'id_number' =>
                        $studentId
                ],

                [
                    'school_id' =>
                        $studentId
                ]

            ]

        ]);


    if (!$student) {

        echo json_encode([
            'success' => false,
            'message' => 'Student record not found.'
        ]);

        exit;
    }


    echo json_encode([

        'success' => true,

        'tracking_request' =>
            $student['tracking_request']
            ?? 'None',

        'location_permission' =>
            $student['location_permission']
            ?? 'Not Granted',

        'tracking_active' =>
            $student['tracking_active']
            ?? false

    ]);


} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([

        'success' => false,

        'message' =>
            $e->getMessage()

    ]);

}
<?php

session_start();

header(
    'Content-Type: application/json; charset=utf-8'
);

require_once __DIR__ . '/../db_connect.php';


if (!isset($_SESSION['student_id'])) {

    echo json_encode([
        'success' => false,
        'message' => 'Student session not found.'
    ]);

    exit;
}


$permission =
    trim(
        (string)(
            $_POST['location_permission']
            ?? ''
        )
    );


if (
    !in_array(
        $permission,
        ['Granted', 'Denied'],
        true
    )
) {

    echo json_encode([
        'success' => false,
        'message' => 'Invalid permission.'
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


    $result =
        $students->updateOne(

            [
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
            ],

            [
                '$set' => [

                    'location_permission' =>
                        $permission,

                    'tracking_active' =>
                        $permission === 'Granted',

                    'location_tracking_active' =>
                        $permission === 'Granted',

                    'location_permission_at' =>
                        new MongoDB\BSON\UTCDateTime()

                ]
            ]
        );


    if (
        $result->getMatchedCount() < 1
    ) {

        echo json_encode([
            'success' => false,
            'message' => 'Student record not found.'
        ]);

        exit;
    }


    echo json_encode([

        'success' => true,

        'message' =>
            'Location permission updated.',

        'permission' =>
            $permission

    ]);


} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([

        'success' => false,

        'message' =>
            $e->getMessage()

    ]);

}
<?php

namespace Database\Seeders;

use App\Models\College;
use App\Models\Major;
use Illuminate\Database\Seeder;

class CollegeSeeder extends Seeder
{
    public function run(): void
    {
        $colleges = [
            ['name' => 'Harvard University', 'country' => 'USA'],
            ['name' => 'Stanford University', 'country' => 'USA'],
            ['name' => 'MIT', 'country' => 'USA'],
            ['name' => 'University of Cambridge', 'country' => 'UK'],
            ['name' => 'Oxford University', 'country' => 'UK'],
            ['name' => 'Tel Aviv University', 'country' => 'Israel'],
            ['name' => 'Hebrew University of Jerusalem', 'country' => 'Israel'],
            ['name' => 'Technion - Israel Institute of Technology', 'country' => 'Israel'],
            ['name' => 'University of Toronto', 'country' => 'Canada'],
            ['name' => 'McGill University', 'country' => 'Canada'],
        ];

        $majors = [
            'Computer Science',
            'Software Engineering',
            'Data Science',
            'Artificial Intelligence',
            'Business Administration',
            'Economics',
            'Psychology',
            'Medicine',
            'Law',
            'Engineering',
            'Physics',
            'Mathematics',
            'Chemistry',
            'Biology',
            'Communications',
        ];

        foreach ($colleges as $collegeData) {
            $college = College::updateOrCreate(
                ['name' => $collegeData['name']],
                $collegeData
            );

            // Attach random majors to each college
            $randomMajors = collect($majors)->random(rand(5, 10));
            foreach ($randomMajors as $majorName) {
                $major = Major::firstOrCreate(['name' => $majorName]);
                if (!$college->majors()->where('major_id', $major->id)->exists()) {
                    $college->majors()->attach($major->id);
                }
            }
        }

        // Israeli institutions first (University of Haifa, Open University, ...) with Arabic/Hebrew names: idempotent.
        \Illuminate\Support\Facades\Artisan::call('institutions:ensure-israeli');
    }
}

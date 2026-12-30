class IndividualStudentModel {
  final String studentId;
  final String studentName;
  final String? course;
  final String? campus;
  final String? section;
  final String? academicYear;
  final String? coachingType;
  final String? fatherName;
  final String? branchName;

  IndividualStudentModel({
    required this.studentId,
    required this.studentName,
    this.course,
    this.campus,
    this.section,
    this.academicYear,
    this.coachingType,
    this.fatherName,
    this.branchName,
  });

  factory IndividualStudentModel.fromJson(Map<String, dynamic> json) {
    String? branchName;
    if (json['branch'] is Map) {
      final val = json['branch']['name'] ?? json['branch']['branch_name'];
      if (val != null && val.toString().trim().isNotEmpty) {
        branchName = val.toString();
      }
    } else if (json['branch_name'] != null &&
        json['branch_name'].toString().trim().isNotEmpty) {
      branchName = json['branch_name'].toString();
    } else if (json['campus_name'] != null &&
        json['campus_name'].toString().trim().isNotEmpty) {
      branchName = json['campus_name'].toString();
    }
    return IndividualStudentModel(
      studentId: (json['student_id'] ?? '').toString(),
      studentName: (json['student_name'] ?? '').toString(),
      course: json['course']?.toString(),
      campus: json['campus']?.toString(),
      section: json['section']?.toString(),
      academicYear: json['academic_year']?.toString(),
      coachingType: json['coaching_type']?.toString(),
      fatherName: json['father_name']?.toString(),
      branchName: branchName,
    );
  }
}

class IndividualReportRow {
  final String category;
  final String subject;
  final String exdate;
  final dynamic phyTot;
  final dynamic cheTot;
  final dynamic botTot;
  final dynamic zooTot;
  final dynamic bioTot;
  final dynamic netTot;
  final int totMark;

  final int phyR, phyW, phyL;
  final int cheR, cheW, cheL;
  final int botR, botW, botL;
  final int zooR, zooW, zooL;
  final int bioR, bioW, bioL;

  IndividualReportRow({
    required this.category,
    required this.subject,
    required this.exdate,
    this.phyTot,
    this.cheTot,
    this.botTot,
    this.zooTot,
    this.bioTot,
    this.netTot,
    this.totMark = 0,
    this.phyR = 0,
    this.phyW = 0,
    this.phyL = 0,
    this.cheR = 0,
    this.cheW = 0,
    this.cheL = 0,
    this.botR = 0,
    this.botW = 0,
    this.botL = 0,
    this.zooR = 0,
    this.zooW = 0,
    this.zooL = 0,
    this.bioR = 0,
    this.bioW = 0,
    this.bioL = 0,
  });

  static int _toInt(dynamic v) {
    if (v == null) return 0;
    if (v is int) return v;
    if (v is double) return v.round();
    return int.tryParse(v.toString()) ??
        double.tryParse(v.toString())?.round() ??
        0;
  }

  static double _toDouble(dynamic v) {
    if (v == null) return 0;
    if (v is num) return v.toDouble();
    return double.tryParse(v.toString()) ?? 0;
  }

  factory IndividualReportRow.fromJson(Map<String, dynamic> json) {
    return IndividualReportRow(
      category: (json['category'] ?? '').toString(),
      subject: (json['subject'] ?? '').toString(),
      exdate: (json['exdate'] ?? '').toString(),
      phyTot: json['phy_tot'],
      cheTot: json['che_tot'],
      botTot: json['bot_tot'],
      zooTot: json['zoo_tot'],
      bioTot: json['bio_tot'],
      netTot: json['nettot'],
      totMark: _toInt(json['totmark']),
      phyR: _toInt(json['phy_r']),
      phyW: _toInt(json['phy_w']),
      phyL: _toInt(json['phy_l']),
      cheR: _toInt(json['che_r']),
      cheW: _toInt(json['che_w']),
      cheL: _toInt(json['che_l']),
      botR: _toInt(json['bot_r']),
      botW: _toInt(json['bot_w']),
      botL: _toInt(json['bot_l']),
      zooR: _toInt(json['zoo_r']),
      zooW: _toInt(json['zoo_w']),
      zooL: _toInt(json['zoo_l']),
      bioR: _toInt(json['bio_r']),
      bioW: _toInt(json['bio_w']),
      bioL: _toInt(json['bio_l']),
    );
  }

  dynamic getSubjectTot(String key) {
    switch (key) {
      case 'phy':
        return phyTot;
      case 'che':
        return cheTot;
      case 'bot':
        return botTot;
      case 'zoo':
        return zooTot;
      case 'bio':
        return bioTot;
      default:
        return null;
    }
  }

  int getSubjectR(String key) {
    switch (key) {
      case 'phy':
        return phyR;
      case 'che':
        return cheR;
      case 'bot':
        return botR;
      case 'zoo':
        return zooR;
      case 'bio':
        return bioR;
      default:
        return 0;
    }
  }

  int getSubjectW(String key) {
    switch (key) {
      case 'phy':
        return phyW;
      case 'che':
        return cheW;
      case 'bot':
        return botW;
      case 'zoo':
        return zooW;
      case 'bio':
        return bioW;
      default:
        return 0;
    }
  }

  int getSubjectL(String key) {
    switch (key) {
      case 'phy':
        return phyL;
      case 'che':
        return cheL;
      case 'bot':
        return botL;
      case 'zoo':
        return zooL;
      case 'bio':
        return bioL;
      default:
        return 0;
    }
  }

  int getSubjectQuestions(String key) =>
      getSubjectR(key) + getSubjectW(key) + getSubjectL(key);

  bool hasSubjectData(String key) =>
      getSubjectR(key) > 0 ||
      getSubjectW(key) > 0 ||
      getSubjectL(key) > 0 ||
      _toDouble(getSubjectTot(key)) > 0;

  bool get isAbsent =>
      _toDouble(phyTot) == 0 &&
      _toDouble(cheTot) == 0 &&
      _toDouble(botTot) == 0 &&
      _toDouble(zooTot) == 0 &&
      _toDouble(bioTot) == 0 &&
      _toDouble(netTot) == 0;

  bool get hasBio => bioR != 0 || bioW != 0 || bioL != 0;

  /// Same display logic as PDF blade template
  String getSubjectDisplay(String key) {
    if (isAbsent) return 'AB';
    final currentValue = getSubjectTot(key);
    if (hasBio) {
      if (key == 'bot' || key == 'zoo') return '-';
      if (key == 'bio') return currentValue?.toString() ?? 'AB';
      return currentValue?.toString() ?? 'AB';
    } else {
      if (key == 'bio') return '-';
      return currentValue?.toString() ?? 'AB';
    }
  }

  String get formattedDate {
    if (exdate.isEmpty) return '';
    try {
      final dt = DateTime.parse(exdate);
      return "${dt.day.toString().padLeft(2, '0')}-${dt.month.toString().padLeft(2, '0')}-${dt.year}";
    } catch (_) {
      return exdate;
    }
  }
}

class IndividualReportResponse {
  final IndividualStudentModel student;
  final List<IndividualReportRow> report;
  final Map<String, dynamic> average;
  final Map<String, Map<String, dynamic>> categoryAverages;
  final int marksCount;

  IndividualReportResponse({
    required this.student,
    required this.report,
    required this.average,
    required this.categoryAverages,
    required this.marksCount,
  });

  factory IndividualReportResponse.fromJson(Map<String, dynamic> json) {
    final studentJson = json['student'] as Map<String, dynamic>? ?? {};
    final reportList = (json['report'] as List? ?? [])
        .map((e) => IndividualReportRow.fromJson(e as Map<String, dynamic>))
        .toList();

    final catAvgMap = <String, Map<String, dynamic>>{};
    final rawCatAvg = json['category_averages'];
    if (rawCatAvg is Map) {
      rawCatAvg.forEach((key, value) {
        if (value is Map) {
          catAvgMap[key.toString()] = Map<String, dynamic>.from(value);
        }
      });
    }

    return IndividualReportResponse(
      student: IndividualStudentModel.fromJson(studentJson),
      report: reportList,
      average: Map<String, dynamic>.from(json['average'] ?? {}),
      categoryAverages: catAvgMap,
      marksCount: (json['marks_count'] ?? 0) is int
          ? json['marks_count']
          : int.tryParse(json['marks_count'].toString()) ?? 0,
    );
  }

  Map<String, List<IndividualReportRow>> get groupedByCategory {
    final map = <String, List<IndividualReportRow>>{};
    for (var r in report) {
      map.putIfAbsent(r.category, () => []).add(r);
    }
    return map;
  }

  /// Category-wise average + maxMark (PDF Blade logic match)
  Map<String, String> getCategoryAverageLabels(List<IndividualReportRow> rows) {
    String avgWithMax(String key) {
      final values = <double>[];
      int maxQuestions = 0;
      for (final r in rows) {
        final v = r.getSubjectTot(key);
        if (v != null) {
          final numVal = double.tryParse(v.toString());
          if (numVal != null) {
            values.add(numVal);
          }
        }
        final q = r.getSubjectQuestions(key);
        if (q > maxQuestions) maxQuestions = q;
      }
      final avg = values.isEmpty
          ? 0
          : (values.reduce((a, b) => a + b) / values.length).round();
      if (maxQuestions > 0) {
        return '$avg / ${maxQuestions * 4}';
      }
      return '$avg';
    }

    final totalValues = <double>[];
    int totalMax = 0;
    for (final r in rows) {
      if (r.netTot != null) {
        final numVal = double.tryParse(r.netTot.toString());
        if (numVal != null) {
          totalValues.add(numVal);
        }
      }
      if (r.totMark > totalMax) totalMax = r.totMark;
    }
    final avgTotal = totalValues.isEmpty
        ? 0
        : (totalValues.reduce((a, b) => a + b) / totalValues.length).round();

    return {
      'phy': avgWithMax('phy'),
      'che': avgWithMax('che'),
      'bot': avgWithMax('bot'),
      'zoo': avgWithMax('zoo'),
      'bio': avgWithMax('bio'),
      'total': (avgTotal > 0 && totalMax > 0)
          ? '$avgTotal / $totalMax'
          : '$avgTotal',
    };
  }
}

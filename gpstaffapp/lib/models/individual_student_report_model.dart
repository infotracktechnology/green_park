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

    // Parse category_averages safely (if backend sends it)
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

  /// Category-wise average (backend se lega, warna rows se khud calculate karega)
  Map<String, dynamic> getCategoryAverage(
    String category,
    List<IndividualReportRow> rows,
  ) {
    if (categoryAverages.containsKey(category) &&
        categoryAverages[category]!.isNotEmpty) {
      return categoryAverages[category]!;
    }

    int calcAvg(dynamic Function(IndividualReportRow) selector) {
      final values = <double>[];
      for (final r in rows) {
        final v = selector(r);
        if (v == null) continue;
        final numVal = double.tryParse(v.toString());
        if (numVal != null && numVal > 0) {
          values.add(numVal);
        }
      }
      if (values.isEmpty) return 0;
      final sum = values.reduce((a, b) => a + b);
      return (sum / values.length).round();
    }

    return {
      'phy': calcAvg((r) => r.phyTot),
      'che': calcAvg((r) => r.cheTot),
      'bot': calcAvg((r) => r.botTot),
      'zoo': calcAvg((r) => r.zooTot),
      'bio': calcAvg((r) => r.bioTot),
      'total': calcAvg((r) => r.netTot),
    };
  }
}